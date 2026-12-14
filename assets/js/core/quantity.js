/**
 * EverShelf core — extensible, data-driven package quantity & unit parser.
 *
 * Loaded before app.js (zero DOM dependencies; works in browser and Node).
 *
 * Design:
 *   - All supported units live in the declarative DEFAULT_QUANTITY_UNITS table.
 *     Adding a unit or alias is a data entry — never regex surgery.
 *   - Compiled regexes sort aliases longest-first and enforce Unicode non-letter
 *     boundaries (`(?![\p{L}])`), so "5.4lb" matches `lb` (never `l` → ml) and
 *     "1 gallon" matches `gallon` (never `g`).
 *   - Dual-unit labels (e.g. "NET WT. 7.25 OZ (206g)", "23 Oz / 680 ml") prefer
 *     the manufacturer's explicit metric quantity over a converted imperial one.
 *   - Compound imperial weights (e.g. "1 lb 4 oz") are summed into canonical grams.
 *   - Custom parsers can be created via `createQuantityParser(unitSpecs)`.
 */
(function (root) {
    'use strict';

    /**
     * Declarative unit registry.
     * Every unit converts to an EverShelf canonical base unit (`g` or `ml`).
     */
    const DEFAULT_QUANTITY_UNITS = Object.freeze([
        // Metric mass (base: g)
        Object.freeze({
            id: 'kg',
            aliases: Object.freeze(['kg', 'kgs', 'kilo', 'kilos', 'kilogram', 'kilograms', 'kilogramme', 'kilogrammes', 'chilogrammo', 'chilogrammi']),
            base: 'g',
            factor: 1000,
            system: 'metric',
            family: 'mass',
        }),
        Object.freeze({
            id: 'g',
            aliases: Object.freeze(['g', 'gr', 'gm', 'gms', 'gram', 'grams', 'gramme', 'grammes', 'grammo', 'grammi']),
            base: 'g',
            factor: 1,
            system: 'metric',
            family: 'mass',
        }),
        Object.freeze({
            id: 'mg',
            aliases: Object.freeze(['mg', 'milligram', 'milligrams', 'milligramme', 'milligrammes', 'milligrammo', 'milligrammi']),
            base: 'g',
            factor: 0.001,
            system: 'metric',
            family: 'mass',
        }),

        // Metric volume (base: ml)
        Object.freeze({
            id: 'l',
            aliases: Object.freeze(['l', 'lt', 'ltr', 'ltrs', 'liter', 'liters', 'litre', 'litres', 'litro', 'litri']),
            base: 'ml',
            factor: 1000,
            system: 'metric',
            family: 'volume',
        }),
        Object.freeze({
            id: 'dl',
            aliases: Object.freeze(['dl', 'deciliter', 'deciliters', 'decilitre', 'decilitres']),
            base: 'ml',
            factor: 100,
            system: 'metric',
            family: 'volume',
        }),
        Object.freeze({
            id: 'cl',
            aliases: Object.freeze(['cl', 'centiliter', 'centiliters', 'centilitre', 'centilitres']),
            base: 'ml',
            factor: 10,
            system: 'metric',
            family: 'volume',
        }),
        Object.freeze({
            id: 'ml',
            aliases: Object.freeze(['ml', 'milliliter', 'milliliters', 'millilitre', 'millilitres', 'millilitro', 'millilitri']),
            base: 'ml',
            factor: 1,
            system: 'metric',
            family: 'volume',
        }),

        // Imperial / US customary mass (base: g)
        Object.freeze({
            id: 'lb',
            aliases: Object.freeze(['lb', 'lbs', 'pound', 'pounds']),
            base: 'g',
            factor: 453.59237,
            system: 'imperial',
            family: 'mass',
        }),
        Object.freeze({
            id: 'oz',
            aliases: Object.freeze(['oz', 'ozs', 'ounce', 'ounces']),
            base: 'g',
            factor: 28.349523125,
            system: 'imperial',
            family: 'mass',
        }),

        // Imperial / US customary volume (base: ml)
        Object.freeze({
            id: 'fl_oz',
            aliases: Object.freeze(['fl oz', 'fl. oz', 'fl.oz', 'floz', 'fluid oz', 'fluid ounce', 'fluid ounces']),
            base: 'ml',
            factor: 29.5735295625,
            system: 'imperial',
            family: 'volume',
        }),
        Object.freeze({
            id: 'gal',
            aliases: Object.freeze(['gal', 'gals', 'gallon', 'gallons']),
            base: 'ml',
            factor: 3785.411784,
            system: 'imperial',
            family: 'volume',
        }),
        Object.freeze({
            id: 'qt',
            aliases: Object.freeze(['qt', 'qts', 'quart', 'quarts']),
            base: 'ml',
            factor: 946.352946,
            system: 'imperial',
            family: 'volume',
        }),
        Object.freeze({
            id: 'pt',
            aliases: Object.freeze(['pt', 'pts', 'pint', 'pints']),
            base: 'ml',
            factor: 473.176473,
            system: 'imperial',
            family: 'volume',
        }),
    ]);

    function escapeRegExp(str) {
        return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    /** Normalize an alias key for lookup (lowercase, collapsed whitespace). */
    function normalizeAliasKey(raw) {
        return String(raw || '').toLowerCase().replace(/\s+/g, ' ').trim();
    }

    /**
     * Parse a locale-tolerant positive decimal number ("5.4", "1,5", "1,250.5").
     * Returns null for zero, negative, or non-finite values.
     */
    function parseQuantityNumber(raw) {
        if (raw == null) return null;
        let s = String(raw).trim();
        if (!s) return null;

        const hasDot = s.includes('.');
        const hasComma = s.includes(',');
        if (hasDot && hasComma) {
            if (s.lastIndexOf(',') > s.lastIndexOf('.')) {
                // European: 1.250,5 -> 1250.5
                s = s.replace(/\./g, '').replace(',', '.');
            } else {
                // US/UK: 1,250.5 -> 1250.5
                s = s.replace(/,/g, '');
            }
        } else if (hasComma) {
            if (/^[1-9]\d{0,2}(?:,\d{3})+$/.test(s)) {
                s = s.replace(/,/g, '');
            } else {
                s = s.replace(',', '.');
            }
        }

        const n = Number(s);
        if (!Number.isFinite(n) || n <= 0) return null;
        return n;
    }

    /**
     * Clean rounding for canonical g/ml outputs.
     * Metric values preserve exact decimal precision (removing FP noise);
     * converted imperial values round to nearest whole g/ml when >= 10,
     * or 1 decimal place when < 10.
     */
    function roundNormalizedQuantity(value, system) {
        if (system === 'imperial') {
            return value >= 10
                ? Math.round(value)
                : Math.round(value * 10) / 10;
        }
        return Math.round(value * 1000) / 1000;
    }

    /**
     * Build a compiled, immutable quantity parser from a list of unit specs.
     */
    function createQuantityParser(unitSpecs) {
        const specs = Array.isArray(unitSpecs) ? unitSpecs : DEFAULT_QUANTITY_UNITS;
        const aliasMap = new Map();
        const aliasList = [];

        for (const spec of specs) {
            for (const alias of spec.aliases) {
                const key = normalizeAliasKey(alias);
                if (!key || aliasMap.has(key)) continue;
                aliasMap.set(key, spec);
                aliasList.push(key);
            }
        }

        // Longest aliases first so "fl oz" beats "oz", "kg" beats "g", "lbs" beats "lb".
        aliasList.sort((a, b) => b.length - a.length);

        const unitAlt = aliasList
            .map(a => escapeRegExp(a).replace(/ /g, '\\s+'))
            .join('|');

        const numberPattern = '\\d+(?:[.,]\\d+)*';
        // Strict non-letter lookahead prevents "5.4lb" -> "l" or "1 gallon" -> "g".
        const unitBoundary = '(?:\\.)?(?![\\p{L}])';

        const multiPackRegex = new RegExp(
            `(?<![\\d.,])(\\d+)\\s*[x×]\\s*(${numberPattern})\\s*(${unitAlt})${unitBoundary}`,
            'giu'
        );
        const singleRegex = new RegExp(
            `(?<![\\d.,])(${numberPattern})\\s*(${unitAlt})${unitBoundary}`,
            'giu'
        );

        function lookupUnit(rawUnit) {
            return aliasMap.get(normalizeAliasKey(rawUnit)) || null;
        }

        function scanMultiPacks(text) {
            const results = [];
            multiPackRegex.lastIndex = 0;
            let m;
            while ((m = multiPackRegex.exec(text)) !== null) {
                const count = parseInt(m[1], 10);
                const rawVal = parseQuantityNumber(m[2]);
                const spec = lookupUnit(m[3]);
                if (!count || count <= 0 || rawVal === null || !spec) continue;
                const normalized = roundNormalizedQuantity(rawVal * spec.factor, spec.system);
                results.push({
                    unit: 'conf',
                    quantity: normalized,
                    packageUnit: spec.base,
                    confCount: count,
                    system: spec.system,
                    family: spec.family,
                    unitId: spec.id,
                    rawUnit: m[3],
                    index: m.index,
                    end: m.index + m[0].length,
                });
            }
            return results;
        }

        function scanSingles(text) {
            const results = [];
            singleRegex.lastIndex = 0;
            let m;
            while ((m = singleRegex.exec(text)) !== null) {
                const rawVal = parseQuantityNumber(m[1]);
                const spec = lookupUnit(m[2]);
                if (rawVal === null || !spec) continue;
                const rawBase = rawVal * spec.factor;
                results.push({
                    unit: spec.base,
                    quantity: roundNormalizedQuantity(rawBase, spec.system),
                    rawBase,
                    system: spec.system,
                    family: spec.family,
                    unitId: spec.id,
                    rawUnit: m[2],
                    index: m.index,
                    end: m.index + m[0].length,
                });
            }
            return results;
        }

        /**
         * Parse a free-form quantity string (e.g. from Open Food Facts or a spec).
         * Returns null when no recognized mass/volume quantity is found.
         */
        function parse(quantityInfo) {
            if (!quantityInfo) return null;
            const text = String(quantityInfo).trim();
            if (!text) return null;

            // 1. Multi-pack patterns ("6 x 1l", "12 x 12 fl oz", "4 × 125g").
            //    Prefer an explicit metric multi-pack if both imperial and metric appear.
            const multiMatches = scanMultiPacks(text);
            if (multiMatches.length > 0) {
                const chosen = multiMatches.find(r => r.system === 'metric') || multiMatches[0];
                return {
                    unit: 'conf',
                    quantity: chosen.quantity,
                    packageUnit: chosen.packageUnit,
                    confCount: chosen.confCount,
                    weightInfo: text,
                    system: chosen.system,
                    family: chosen.family,
                };
            }

            // 2. Single package patterns ("500 g", "5.4lb", "10 fl oz", "NET WT. 7.25 OZ (206g)").
            const singleMatches = scanSingles(text);
            if (singleMatches.length === 0) return null;

            // Dual-unit labels (e.g. "2.31 oz (65g)", "23 Oz / 680 ml"):
            // prefer the manufacturer's explicit metric quantity.
            const metricMatch = singleMatches.find(r => r.system === 'metric');
            if (metricMatch) {
                return {
                    unit: metricMatch.unit,
                    quantity: metricMatch.quantity,
                    weightInfo: text,
                    system: 'metric',
                    family: metricMatch.family,
                };
            }

            // Compound imperial weight ("1 lb 4 oz", "2 lbs, 8 oz").
            if (singleMatches.length >= 2
                && singleMatches[0].unitId === 'lb'
                && singleMatches[1].unitId === 'oz') {
                const between = text.slice(singleMatches[0].end, singleMatches[1].index).trim();
                if (between === '' || /^[,+&]$|^and$/i.test(between)) {
                    const totalGrams = roundNormalizedQuantity(
                        singleMatches[0].rawBase + singleMatches[1].rawBase,
                        'imperial'
                    );
                    return {
                        unit: 'g',
                        quantity: totalGrams,
                        weightInfo: text,
                        system: 'imperial',
                        family: 'mass',
                    };
                }
            }

            const first = singleMatches[0];
            return {
                unit: first.unit,
                quantity: first.quantity,
                weightInfo: text,
                system: first.system,
                family: first.family,
            };
        }

        /**
         * Drop-in replacement for app.js `detectUnitAndQuantity(quantityInfo)`.
         * Always returns `{ unit, quantity, weightInfo, [packageUnit, confCount] }`.
         */
        function detectUnitAndQuantity(quantityInfo) {
            if (!quantityInfo) return { unit: 'pz', quantity: 1, weightInfo: '' };
            const parsed = parse(quantityInfo);
            if (!parsed) return { unit: 'pz', quantity: 1, weightInfo: String(quantityInfo) };
            const out = {
                unit: parsed.unit,
                quantity: parsed.quantity,
                weightInfo: String(quantityInfo),
            };
            if (parsed.packageUnit) out.packageUnit = parsed.packageUnit;
            if (parsed.confCount) out.confCount = parsed.confCount;
            return out;
        }

        return Object.freeze({
            units: specs,
            parse,
            scanMultiPacks,
            scanSingles,
            detectUnitAndQuantity,
        });
    }

    const BULK_UNITS = Object.freeze({ g: true, ml: true });
    const DISCRETE_UNITS = Object.freeze({ pz: true, conf: true });

    /**
     * Pure state transition for the product form's unit selector (`#pf-unit`).
     * Prevents bulk quantities (e.g. `500 g`, `1000 ml`) from leaking into
     * discrete units (`conf`, `pz`) when switching units, and preserves package
     * sizes across round-trip switches (`500 g` -> `1 conf (500 g)` -> `500 g`).
     *
     * Null return fields mean "leave the corresponding input unchanged".
     */
    function computeProductFormUnitTransition(state) {
        const prev = String(state && state.prevUnit || '').trim().toLowerCase();
        const next = String(state && state.nextUnit || '').trim().toLowerCase();
        const curQty = parseQuantityNumber(state && state.curQty);
        const curConfSize = parseQuantityNumber(state && state.confSize);
        const curConfUnit = String(state && state.confUnit || '').trim().toLowerCase();
        const fallbackBulk = parseQuantityNumber(state && state.fallbackBulkQty);
        const showConfRow = next === 'conf';

        let qty = null;
        let confSize = null;
        let confUnit = null;

        if (!next || prev === next) {
            return { qty, confSize, confUnit, showConfRow };
        }

        const fromBulk = !!BULK_UNITS[prev];
        const toBulk = !!BULK_UNITS[next];

        if (fromBulk && next === 'conf') {
            // Carry bulk weight/volume into the package-size fields and reset count to 1.
            if (curQty !== null && curQty > 0 && (!curConfSize || curQty >= 10)) {
                confSize = curQty;
                confUnit = prev;
            }
            qty = 1;
        } else if (fromBulk && next === 'pz') {
            // A bulk number like 500 g should not become 500 pieces; keep small counts (e.g. 2).
            if (curQty !== null && curQty >= 20) {
                qty = 1;
            }
        } else if (prev === 'conf' && toBulk) {
            // Restore the package size back into the bulk quantity when leaving `conf`.
            if (curConfSize !== null && curConfSize > 0) {
                qty = curConfSize;
            } else if ((curQty === null || curQty <= 5) && fallbackBulk !== null && fallbackBulk > 0) {
                qty = fallbackBulk;
            }
        } else if (prev === 'pz' && toBulk) {
            // Switching from default `1 pz` to `g`/`ml` adopts the category's bulk suggestion.
            if (curQty === 1 && fallbackBulk !== null && fallbackBulk > 0) {
                qty = fallbackBulk;
            }
        } else if (DISCRETE_UNITS[prev] && next === 'conf') {
            if (curConfUnit && !BULK_UNITS[curConfUnit]) {
                confUnit = 'g';
            }
        }

        return { qty, confSize, confUnit, showConfRow };
    }

    const defaultParser = createQuantityParser(DEFAULT_QUANTITY_UNITS);

    root.DEFAULT_QUANTITY_UNITS = DEFAULT_QUANTITY_UNITS;
    root.createQuantityParser = createQuantityParser;
    root.parseQuantityNumber = parseQuantityNumber;
    root.parseQuantityString = defaultParser.parse;
    root.detectUnitAndQuantity = defaultParser.detectUnitAndQuantity;
    root.computeProductFormUnitTransition = computeProductFormUnitTransition;
})(typeof globalThis !== 'undefined' ? globalThis : window);
