// node scripts/check-quantity-parser.mjs — no browser or network needed.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const qtySrc = readFileSync(new URL('../assets/js/core/quantity.js', import.meta.url), 'utf8');
const appSrc = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');
const html = readFileSync(new URL('../index.html', import.meta.url), 'utf8');
const sw = readFileSync(new URL('../sw.js', import.meta.url), 'utf8');

// 1. Wiring checks
const qtyTagIdx = html.indexOf('assets/js/core/quantity.js');
const appTagIdx = html.indexOf('assets/js/app.js');
assert.notEqual(qtyTagIdx, -1, 'index.html must load assets/js/core/quantity.js');
assert.ok(qtyTagIdx < appTagIdx, 'quantity.js must load before app.js');
assert.match(sw, /assets\/js\/core\/quantity\.js/, 'sw.js must precache quantity.js');
assert.equal(
    /^function detectUnitAndQuantity\(/m.test(appSrc),
    false,
    'app.js must not shadow core detectUnitAndQuantity()'
);

// Load core module + parseQtyFromSpec from app.js in an isolated VM context
const parseQtyStart = appSrc.search(/^function parseQtyFromSpec\(/m);
assert.notEqual(parseQtyStart, -1, 'parseQtyFromSpec found in app.js');
const parseQtyFn = appSrc.slice(parseQtyStart, appSrc.indexOf('\n}', parseQtyStart) + 2);

const ctx = {};
ctx.globalThis = ctx;
runInNewContext(qtySrc + '\n' + parseQtyFn, ctx);

const { detectUnitAndQuantity, parseQuantityString, createQuantityParser, DEFAULT_QUANTITY_UNITS } = ctx;

// 2. Regression cases from real Open Food Facts labels
const cases = [
    // The original bug: "5.4lb" used to match "l" -> 5400 ml
    ['5.4lb', { unit: 'g', quantity: 2449 }],
    ['5.4 lb', { unit: 'g', quantity: 2449 }],
    ['2 lbs 114 servings', { unit: 'g', quantity: 907 }],
    ['3 lb', { unit: 'g', quantity: 1361 }],
    ['16 oz', { unit: 'g', quantity: 454 }],
    ['17.5oz', { unit: 'g', quantity: 496 }],
    ['0.25 oz', { unit: 'g', quantity: 7.1 }],

    // Imperial volumes (must not match "g" in gallon or "oz" in fl oz)
    ['10 fl oz', { unit: 'ml', quantity: 296 }],
    ['1 fl oz', { unit: 'ml', quantity: 30 }],
    ['16 fl. oz.', { unit: 'ml', quantity: 473 }],
    ['12 floz', { unit: 'ml', quantity: 355 }],
    ['1 gallon', { unit: 'ml', quantity: 3785 }],
    ['1 gal', { unit: 'ml', quantity: 3785 }],
    ['1 qt', { unit: 'ml', quantity: 946 }],
    ['1 pt', { unit: 'ml', quantity: 473 }],

    // Dual-unit labels: prefer explicit metric value
    ['349 g (12.3 oz)', { unit: 'g', quantity: 349 }],
    ['2.31 oz (65g)', { unit: 'g', quantity: 65 }],
    ['23 Oz / 680 ml', { unit: 'ml', quantity: 680 }],
    ['15.5 oz (439.4 g)', { unit: 'g', quantity: 439.4 }],
    ['1 oz (28g)', { unit: 'g', quantity: 28 }],
    ['15 oz. (425g)', { unit: 'g', quantity: 425 }],
    ['NET WT. 7.25 OZ (206g)', { unit: 'g', quantity: 206 }],
    ['4.6 oz (130 g)', { unit: 'g', quantity: 130 }],
    ['16 fl oz (473 ml)', { unit: 'ml', quantity: 473 }],

    // Compound imperial weights
    ['1 lb 4 oz', { unit: 'g', quantity: 567 }],
    ['2 lbs, 8 oz', { unit: 'g', quantity: 1134 }],

    // Metric singles (decimal dot, comma, thousands, aliases)
    ['500 g', { unit: 'g', quantity: 500 }],
    ['500g', { unit: 'g', quantity: 500 }],
    ['250 gr', { unit: 'g', quantity: 250 }],
    ['1.5 kg', { unit: 'g', quantity: 1500 }],
    ['1,5 kg', { unit: 'g', quantity: 1500 }],
    ['1,500 g', { unit: 'g', quantity: 1500 }],
    ['500 mg', { unit: 'g', quantity: 0.5 }],
    ['750 ml', { unit: 'ml', quantity: 750 }],
    ['33 cl', { unit: 'ml', quantity: 330 }],
    ['5 dl', { unit: 'ml', quantity: 500 }],
    ['1 l', { unit: 'ml', quantity: 1000 }],
    ['1L', { unit: 'ml', quantity: 1000 }],
    ['1.5 litres', { unit: 'ml', quantity: 1500 }],

    // Multi-packs (metric, imperial, unicode multiplication sign, dual-unit)
    ['6 x 1l', { unit: 'conf', quantity: 1000, packageUnit: 'ml', confCount: 6 }],
    ['4 × 125g', { unit: 'conf', quantity: 125, packageUnit: 'g', confCount: 4 }],
    ['12 x 12 fl oz', { unit: 'conf', quantity: 355, packageUnit: 'ml', confCount: 12 }],
    ['2 x 5 lb', { unit: 'conf', quantity: 2268, packageUnit: 'g', confCount: 2 }],
    ['12 x 12 fl oz (12 x 355 ml)', { unit: 'conf', quantity: 355, packageUnit: 'ml', confCount: 12 }],

    // Non-matches / boundary safety (must fall back to pz: 1)
    ['', { unit: 'pz', quantity: 1 }],
    [null, { unit: 'pz', quantity: 1 }],
    ['100 cal', { unit: 'pz', quantity: 1 }],
    ['24 pack', { unit: 'pz', quantity: 1 }],
    ['120 capsules', { unit: 'pz', quantity: 1 }],
    ['6 pieces', { unit: 'pz', quantity: 1 }],
    ['0 g', { unit: 'pz', quantity: 1 }],
];

for (const [input, expected] of cases) {
    const actual = detectUnitAndQuantity(input);
    for (const [k, v] of Object.entries(expected)) {
        assert.equal(actual[k], v, `detectUnitAndQuantity(${JSON.stringify(input)}).${k}: got ${actual[k]}, expected ${v}`);
    }
}

// 3. Extensibility: custom unit table via createQuantityParser()
const customParser = createQuantityParser([
    ...DEFAULT_QUANTITY_UNITS,
    { id: 'cup', aliases: ['cup', 'cups'], base: 'ml', factor: 236.588, system: 'imperial', family: 'volume' },
]);
const cupRes = customParser.detectUnitAndQuantity('2 cups');
assert.equal(cupRes.unit, 'ml');
assert.equal(cupRes.quantity, 473);
// Default parser remains untouched
assert.equal(parseQuantityString('2 cups'), null);

// 4. parseQtyFromSpec() integration (spread to normalize VM realm Object.prototype)
assert.deepEqual({ ...ctx.parseQtyFromSpec('5.4lb') }, { kg: 2.449, label: '2449g', type: 'weight' });
assert.deepEqual({ ...ctx.parseQtyFromSpec('200g') }, { kg: 0.2, label: '200g', type: 'weight' });
assert.deepEqual({ ...ctx.parseQtyFromSpec('1.5 kg') }, { kg: 1.5, label: '1500g', type: 'weight' });
assert.deepEqual({ ...ctx.parseQtyFromSpec('500 ml') }, { kg: 0.5, label: '500ml', type: 'weight' });
assert.deepEqual({ ...ctx.parseQtyFromSpec('6 x 330 ml') }, { kg: 1.98, label: '1980ml', type: 'weight' });
assert.deepEqual({ ...ctx.parseQtyFromSpec('2 pz') }, { count: 2, label: '2 pz', type: 'units' });

// 5. computeProductFormUnitTransition() unit-switching ergonomics
const { computeProductFormUnitTransition } = ctx;
assert.equal(typeof computeProductFormUnitTransition, 'function', 'computeProductFormUnitTransition should be exported');

// 500 g -> conf carries 500 g into confSize/confUnit and resets qty to 1
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'g', nextUnit: 'conf', curQty: 500, confSize: '', confUnit: 'g' }) },
    { qty: 1, confSize: 500, confUnit: 'g', showConfRow: true }
);
// 1000 ml -> conf carries 1000 ml into confSize/confUnit and resets qty to 1
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'ml', nextUnit: 'conf', curQty: '1000', confSize: '', confUnit: 'g' }) },
    { qty: 1, confSize: 1000, confUnit: 'ml', showConfRow: true }
);
// Round-trip conf (500 g) -> g restores 500 into qty
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'conf', nextUnit: 'g', curQty: 1, confSize: 500, confUnit: 'g' }) },
    { qty: 500, confSize: null, confUnit: null, showConfRow: false }
);
// conf with empty confSize -> g falls back to category bulk suggestion
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'conf', nextUnit: 'g', curQty: 1, confSize: '', confUnit: 'g', fallbackBulkQty: 450 }) },
    { qty: 450, confSize: null, confUnit: null, showConfRow: false }
);
// 500 g -> pz resets bulk qty to 1 piece
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'g', nextUnit: 'pz', curQty: 500 }) },
    { qty: 1, confSize: null, confUnit: null, showConfRow: false }
);
// Small count 3 g -> pz leaves qty untouched
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'g', nextUnit: 'pz', curQty: 3 }) },
    { qty: null, confSize: null, confUnit: null, showConfRow: false }
);
// Default 1 pz -> g adopts category bulk suggestion
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'pz', nextUnit: 'g', curQty: 1, fallbackBulkQty: 500 }) },
    { qty: 500, confSize: null, confUnit: null, showConfRow: false }
);
// Explicit 3 pz -> g does not overwrite user count
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'pz', nextUnit: 'g', curQty: 3, fallbackBulkQty: 500 }) },
    { qty: null, confSize: null, confUnit: null, showConfRow: false }
);
// 2 pz -> conf preserves count and shows conf row
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'pz', nextUnit: 'conf', curQty: 2, confSize: '', confUnit: 'g' }) },
    { qty: null, confSize: null, confUnit: null, showConfRow: true }
);
// Same-unit transition is a no-op except for showConfRow
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'conf', nextUnit: 'conf', curQty: 500, confSize: '', confUnit: 'g' }) },
    { qty: null, confSize: null, confUnit: null, showConfRow: true }
);

// 6. Household unit system conversions (canonical metric <-> US customary / imperial)
const {
    normalizeUnitSystem,
    toCanonicalQuantity,
    fromCanonicalQuantity,
    formatDisplayNumber,
    getSelectableBulkUnits,
    getUnitStep,
} = ctx;

assert.equal(normalizeUnitSystem('imperial'), 'imperial');
assert.equal(normalizeUnitSystem('IMPERIAL'), 'imperial');
assert.equal(normalizeUnitSystem('metric'), 'metric');
assert.equal(normalizeUnitSystem(''), 'metric');
assert.equal(normalizeUnitSystem(null), 'metric');

assert.deepEqual([...getSelectableBulkUnits('metric')], ['g', 'ml']);
assert.deepEqual([...getSelectableBulkUnits('imperial')], ['oz', 'lb', 'fl_oz', 'cup']);

// toCanonicalQuantity: imperial inputs -> canonical g / ml
assert.deepEqual({ ...toCanonicalQuantity(16, 'oz') }, { quantity: 454, unit: 'g' });
assert.deepEqual({ ...toCanonicalQuantity(2, 'lb') }, { quantity: 907, unit: 'g' });
assert.deepEqual({ ...toCanonicalQuantity(2.5, 'lb') }, { quantity: 1134, unit: 'g' });
assert.deepEqual({ ...toCanonicalQuantity(1, 'cup') }, { quantity: 237, unit: 'ml' });
assert.deepEqual({ ...toCanonicalQuantity(4, 'cup') }, { quantity: 946, unit: 'ml' });
assert.deepEqual({ ...toCanonicalQuantity(12, 'fl_oz') }, { quantity: 355, unit: 'ml' });
assert.deepEqual({ ...toCanonicalQuantity(0.25, 'oz') }, { quantity: 7.1, unit: 'g' });
assert.deepEqual({ ...toCanonicalQuantity(500, 'g') }, { quantity: 500, unit: 'g' });
assert.deepEqual({ ...toCanonicalQuantity(2, 'pz') }, { quantity: 2, unit: 'pz' });

// fromCanonicalQuantity: auto-scaling in imperial mode
// Mass: < 16 oz -> oz; >= 16 oz -> lb
assert.deepEqual({ ...fromCanonicalQuantity(28, 'g', 'imperial') }, { value: 1, unit: 'oz', symbol: 'oz', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(206, 'g', 'imperial') }, { value: 7.25, unit: 'oz', symbol: 'oz', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(425, 'g', 'imperial') }, { value: 15, unit: 'oz', symbol: 'oz', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(454, 'g', 'imperial') }, { value: 1, unit: 'lb', symbol: 'lb', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(907, 'g', 'imperial') }, { value: 2, unit: 'lb', symbol: 'lb', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(1134, 'g', 'imperial') }, { value: 2.5, unit: 'lb', symbol: 'lb', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(2268, 'g', 'imperial') }, { value: 5, unit: 'lb', symbol: 'lb', converted: true });

// Volume: < 1 cup -> fl oz; >= 1 cup -> cup(s)
assert.deepEqual({ ...fromCanonicalQuantity(30, 'ml', 'imperial') }, { value: 1, unit: 'fl_oz', symbol: 'fl oz', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(118, 'ml', 'imperial') }, { value: 4, unit: 'fl_oz', symbol: 'fl oz', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(237, 'ml', 'imperial') }, { value: 1, unit: 'cup', symbol: 'cup', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(355, 'ml', 'imperial') }, { value: 1.5, unit: 'cup', symbol: 'cups', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(473, 'ml', 'imperial') }, { value: 2, unit: 'cup', symbol: 'cups', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(946, 'ml', 'imperial') }, { value: 4, unit: 'cup', symbol: 'cups', converted: true });

// Preferred unit override (e.g. consume modal pinned to oz or fl_oz)
assert.deepEqual({ ...fromCanonicalQuantity(907, 'g', 'imperial', { preferredUnit: 'oz' }) }, { value: 32, unit: 'oz', symbol: 'oz', converted: true });
assert.deepEqual({ ...fromCanonicalQuantity(355, 'ml', 'imperial', { preferredUnit: 'fl_oz' }) }, { value: 12, unit: 'fl_oz', symbol: 'fl oz', converted: true });

// Metric mode leaves values untouched
assert.deepEqual({ ...fromCanonicalQuantity(500, 'g', 'metric') }, { value: 500, unit: 'g', symbol: 'g', converted: false });
assert.deepEqual({ ...fromCanonicalQuantity(2, 'pz', 'imperial') }, { value: 2, unit: 'pz', symbol: 'pz', converted: false });

// Clean number formatting & step sizes
const { convertBetweenBulkUnits } = ctx;
assert.equal(formatDisplayNumber(2.0), '2');
assert.equal(formatDisplayNumber(2.5), '2.5');
assert.equal(formatDisplayNumber(1.25), '1.25');
assert.equal(getUnitStep('cup', 2), 0.25);
assert.equal(getUnitStep('lb', 1), 0.25);
assert.equal(getUnitStep('oz', 8), 1);
assert.equal(getUnitStep('oz', 2), 0.5);

// Direct bulk-unit conversions (same-family exact + cross-family water-density approx)
assert.equal(convertBetweenBulkUnits(2, 'lb', 'oz'), 32);
assert.equal(convertBetweenBulkUnits(32, 'oz', 'lb'), 2);
assert.equal(convertBetweenBulkUnits(4, 'cup', 'fl_oz'), 32);
assert.equal(convertBetweenBulkUnits(32, 'fl_oz', 'cup'), 4);
assert.equal(convertBetweenBulkUnits(2, 'lb', 'cup'), 3.8);
assert.equal(convertBetweenBulkUnits(2, 'lb', 'fl_oz'), 30.7);
assert.equal(convertBetweenBulkUnits(2, 'pz', 'oz'), null);

// Imperial transitions in computeProductFormUnitTransition
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'lb', nextUnit: 'conf', curQty: 2, confSize: '', confUnit: 'oz' }) },
    { qty: 1, confSize: 2, confUnit: 'lb', showConfRow: true }
);
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'lb', nextUnit: 'oz', curQty: 2, confSize: '', confUnit: 'oz' }) },
    { qty: 32, confSize: null, confUnit: null, showConfRow: false }
);
assert.deepEqual(
    { ...computeProductFormUnitTransition({ prevUnit: 'cup', nextUnit: 'fl_oz', curQty: 2, confSize: '', confUnit: 'cup' }) },
    { qty: 16, confSize: null, confUnit: null, showConfRow: false }
);

console.log(`PASS: all ${cases.length} quantity parser cases + imperial unit system, wiring, extensibility, spec integration, and product-form unit transition checks passed.`);
