// node scripts/check-recipe-units.mjs — no browser or network needed.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const src = readFileSync(new URL('../assets/js/core/recipe_units.js', import.meta.url), 'utf8');
const ctx = {};
ctx.globalThis = ctx;
runInNewContext(src, ctx);

const { translateRecipeUnit, parseRecipeAmount, createRecipeUnitConverter, RECIPE_UNIT_SPECS, CULINARY_DENSITIES_G_PER_ML } = ctx;

// 1. Fraction & locale number parsing
assert.equal(parseRecipeAmount('1/2'), 0.5);
assert.equal(parseRecipeAmount('1 1/2'), 1.5);
assert.equal(parseRecipeAmount('1½'), 1.5);
assert.equal(parseRecipeAmount('2,5'), 2.5);

// 2. Exact volume -> ml (spoons, cups, imperial, localized)
const t1 = translateRecipeUnit(1, 'tablespoon', 'ml');
assert.equal(t1.amount, 14.8);
assert.equal(t1.translated, true);
assert.equal(t1.estimated, false);

const t2 = translateRecipeUnit(2, 'tbsp', 'ml');
assert.equal(t2.amount, 29.6);

const t3 = translateRecipeUnit(1, 'teaspoon', 'ml');
assert.equal(t3.amount, 4.93);

const t4 = translateRecipeUnit(1, 'cup', 'ml');
assert.equal(t4.amount, 237);

const t5 = translateRecipeUnit('1 ½', 'tbsp', 'ml');
assert.equal(t5.amount, 22.2);

// Localized spoon units (IT, DE, ES, ZH)
assert.equal(translateRecipeUnit(2, 'cucchiai', 'ml').amount, 29.6);
assert.equal(translateRecipeUnit(1, 'EL', 'ml').amount, 14.8);
assert.equal(translateRecipeUnit(1, 'cucharadita', 'ml').amount, 4.93);
assert.equal(translateRecipeUnit(1, '汤匙', 'ml').amount, 14.8);

// 3. Exact mass -> g
assert.equal(translateRecipeUnit(1, 'lb', 'g').amount, 454);
assert.equal(translateRecipeUnit(8, 'oz', 'g').amount, 227);
assert.equal(translateRecipeUnit(1.5, 'kg', 'g').amount, 1500);

// 4. Culinary cross-family (volume -> g using density table)
const flour = translateRecipeUnit(1, 'cup', 'g', { foodName: 'All-purpose flour' });
assert.equal(flour.amount, 121);
assert.equal(flour.translated, true);
assert.equal(flour.estimated, true);

const honey = translateRecipeUnit(1, 'tbsp', 'g', { foodName: 'Pure honey' });
assert.equal(honey.amount, 21);

const butter = translateRecipeUnit(1, 'tbsp', 'g', { foodName: 'Unsalted butter' });
assert.equal(butter.amount, 14.2);

const sugar = translateRecipeUnit('1/2', 'cup', 'g', { foodName: 'Sugar (granulated)' });
assert.equal(sugar.amount, 101);

// 5. Stock clamping & scaling
const clamped = translateRecipeUnit(500, 'g', 'g', { stockQty: 200 });
assert.equal(clamped.amount, 200);

const scaled = translateRecipeUnit(1, 'tbsp', 'ml', { scaleFactor: 2 });
assert.equal(scaled.amount, 29.6);

// 6. Extensibility via createRecipeUnitConverter
const custom = createRecipeUnitConverter([
    ...RECIPE_UNIT_SPECS,
    { id: 'shot', family: 'volume', factor: 44.36, aliases: ['shot', 'shots'] },
], CULINARY_DENSITIES_G_PER_ML);
assert.equal(custom.translate(2, 'shots', 'ml').amount, 88.7);

console.log('PASS: all recipe unit translation checks passed.');
