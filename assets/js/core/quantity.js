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

    const BULK_UNITS = Object.freeze({ g: true, ml: true, oz: true, lb: true, fl_oz: true, cup: true });
    const DISCRETE_UNITS = Object.freeze({ pz: true, conf: true });

    /**
     * Declarative display/input conversion table for household unit systems.
     * Every mass unit maps to canonical `g`; every volume unit maps to canonical `ml`.
     */
    const DISPLAY_UNIT_SPECS = Object.freeze({
        g:     Object.freeze({ id: 'g',     base: 'g',  factor: 1,             system: 'metric',   family: 'mass',   symbol: 'g' }),
        kg:    Object.freeze({ id: 'kg',    base: 'g',  factor: 1000,          system: 'metric',   family: 'mass',   symbol: 'kg' }),
        ml:    Object.freeze({ id: 'ml',    base: 'ml', factor: 1,             system: 'metric',   family: 'volume', symbol: 'ml' }),
        l:     Object.freeze({ id: 'l',     base: 'ml', factor: 1000,          system: 'metric',   family: 'volume', symbol: 'l' }),
        oz:    Object.freeze({ id: 'oz',    base: 'g',  factor: 28.349523125,  system: 'imperial', family: 'mass',   symbol: 'oz' }),
        lb:    Object.freeze({ id: 'lb',    base: 'g',  factor: 453.59237,     system: 'imperial', family: 'mass',   symbol: 'lb' }),
        fl_oz: Object.freeze({ id: 'fl_oz', base: 'ml', factor: 29.5735295625, system: 'imperial', family: 'volume', symbol: 'fl oz' }),
        cup:   Object.freeze({ id: 'cup',   base: 'ml', factor: 236.5882365,   system: 'imperial', family: 'volume', symbol: 'cup', plural: 'cups' }),
    });

    function normalizeUnitSystem(raw) {
        return String(raw || '').trim().toLowerCase() === 'imperial' ? 'imperial' : 'metric';
    }

    function isImperialUnit(unit) {
        const spec = DISPLAY_UNIT_SPECS[String(unit || '').trim().toLowerCase()];
        return !!(spec && spec.system === 'imperial');
    }

    function isWeightOrVolumeUnit(unit) {
        return Object.prototype.hasOwnProperty.call(DISPLAY_UNIT_SPECS, String(unit || '').trim().toLowerCase());
    }

    function canonicalUnitFor(unit) {
        const u = String(unit || '').trim().toLowerCase();
        const spec = DISPLAY_UNIT_SPECS[u];
        return spec ? spec.base : (u || 'pz');
    }

    function getUnitSymbol(unit, qty) {
        const u = String(unit || '').trim().toLowerCase();
        const spec = DISPLAY_UNIT_SPECS[u];
        if (!spec) return u;
        if (spec.plural && qty != null && Math.abs(Number(qty) - 1) > 1e-6) {
            return spec.plural;
        }
        return spec.symbol;
    }

    function getSelectableBulkUnits(system) {
        return normalizeUnitSystem(system) === 'imperial'
            ? ['oz', 'lb', 'fl_oz', 'cup']
            : ['g', 'ml'];
    }

    /**
     * Snap an imperial conversion value to clean human-readable numbers so
     * round-tripped package sizes (e.g. 907 g -> 2 lb, 454 g -> 1 lb,
     * 425 g -> 15 oz, 946 ml -> 4 cups) don't show noisy decimals.
     */
    function snapImperialValue(val, unitId) {
        if (!Number.isFinite(val) || val <= 0) return 0;
        const intTol = (unitId === 'oz' || unitId === 'fl_oz') ? 0.04 : 0.025;
        const nearestInt = Math.round(val);
        if (nearestInt > 0 && Math.abs(val - nearestInt) <= intTol) {
            return nearestInt;
        }
        const qTol = (unitId === 'oz' || unitId === 'fl_oz') ? 0.03 : 0.02;
        const nearestQuarter = Math.round(val * 4) / 4;
        if (nearestQuarter > 0 && Math.abs(val - nearestQuarter) <= qTol) {
            return nearestQuarter;
        }
        const oneDec = Math.round(val * 10) / 10;
        if (oneDec > 0) return oneDec;
        return Math.round(val * 100) / 100 || 0.01;
    }

    /** Format a numeric value cleanly (strips trailing .0 / .00). */
    function formatDisplayNumber(val) {
        if (!Number.isFinite(val)) return '0';
        const r = Math.round(val * 100) / 100;
        if (Math.abs(r - Math.round(r)) < 1e-6) return String(Math.round(r));
        return String(r);
    }

    /**
     * Convert a user-entered quantity + unit into EverShelf's canonical storage
     * unit (`g`, `ml`, `pz`, or `conf`).
     */
    function toCanonicalQuantity(value, unit) {
        const u = String(unit || '').trim().toLowerCase() || 'pz';
        const n = Number(value);
        const spec = DISPLAY_UNIT_SPECS[u];
        if (!spec || !Number.isFinite(n)) {
            return { quantity: n, unit: u };
        }
        if (n <= 0) {
            return { quantity: 0, unit: spec.base };
        }
        const rawBase = n * spec.factor;
        return {
            quantity: roundNormalizedQuantity(rawBase, spec.system),
            unit: spec.base,
        };
    }

    /**
     * Convert a canonical quantity (`g`, `ml`, `kg`, `l`) into the active
     * household unit system for display or form pre-fill.
     *
     * In `imperial` mode (unless `opts.preferredUnit` pins a specific unit):
     *   - Mass: `< 16 oz` -> `oz`; `>= 16 oz` -> `lb`
     *   - Volume: `< 1 cup` -> `fl_oz`; `>= 1 cup` -> `cup`
     */
    function fromCanonicalQuantity(qty, canonicalUnit, system, opts) {
        const u = String(canonicalUnit || '').trim().toLowerCase() || 'pz';
        const n = Number(qty);
        const spec = DISPLAY_UNIT_SPECS[u];
        const sys = normalizeUnitSystem(system);
        if (!spec || !Number.isFinite(n) || sys !== 'imperial') {
            return {
                value: n,
                unit: u,
                symbol: getUnitSymbol(u, n),
                converted: false,
            };
        }

        const baseAmt = n * spec.factor; // canonical g or ml
        const pref = opts && opts.preferredUnit ? DISPLAY_UNIT_SPECS[String(opts.preferredUnit).toLowerCase()] : null;
        let targetSpec;
        if (pref && pref.family === spec.family) {
            targetSpec = pref;
        } else if (spec.family === 'mass') {
            const oz = baseAmt / DISPLAY_UNIT_SPECS.oz.factor;
            // Threshold 16 oz with 0.04 tolerance so 454 g (16.01 oz) / 453 g (15.98 oz) -> 1 lb
            targetSpec = oz >= 15.96 ? DISPLAY_UNIT_SPECS.lb : DISPLAY_UNIT_SPECS.oz;
        } else {
            const cups = baseAmt / DISPLAY_UNIT_SPECS.cup.factor;
            // Threshold 1 cup with 0.02 tolerance so 236-237 ml -> 1 cup
            targetSpec = cups >= 0.98 ? DISPLAY_UNIT_SPECS.cup : DISPLAY_UNIT_SPECS.fl_oz;
        }

        const rawVal = baseAmt / targetSpec.factor;
        const value = snapImperialValue(rawVal, targetSpec.id);
        return {
            value,
            unit: targetSpec.id,
            symbol: getUnitSymbol(targetSpec.id, value),
            converted: true,
        };
    }

    /**
     * Convert a numeric value between two bulk units (g/kg/ml/l/oz/lb/fl_oz/cup).
     * Same-family conversions are exact; cross-family mass <-> volume conversions
     * approximate 1 g ~= 1 ml (water density) so switching mis-tagged liquid labels
     * (e.g. 2 lb broth -> cups or fl oz) lands in the right ballpark.
     */
    function convertBetweenBulkUnits(value, fromUnit, toUnit) {
        const fromSpec = DISPLAY_UNIT_SPECS[String(fromUnit || '').trim().toLowerCase()];
        const toSpec = DISPLAY_UNIT_SPECS[String(toUnit || '').trim().toLowerCase()];
        const n = Number(value);
        if (!fromSpec || !toSpec || !Number.isFinite(n) || n <= 0) return null;
        if (fromSpec.id === toSpec.id) return n;
        // Convert to base g or ml (1 g ~= 1 ml across mass <-> volume)
        const base = n * fromSpec.factor;
        const raw = base / toSpec.factor;
        return toSpec.system === 'imperial'
            ? snapImperialValue(raw, toSpec.id)
            : roundNormalizedQuantity(raw, 'metric');
    }

    /** Sensible +/- stepper increment for a given unit and current value. */
    function getUnitStep(unit, currentVal) {
        const u = String(unit || '').trim().toLowerCase();
        const val = Number(currentVal) || 0;
        if (u === 'g' || u === 'ml') return val < 50 ? 1 : (val < 500 ? 10 : 50);
        if (u === 'oz' || u === 'fl_oz') return val < 4 ? 0.5 : (val < 16 ? 1 : 2);
        if (u === 'lb' || u === 'cup') return 0.25;
        return 1;
    }

    /** Default quantity suggested when manually switching into a unit. */
    function getDefaultQtyForUnit(unit) {
        const u = String(unit || '').trim().toLowerCase();
        switch (u) {
            case 'g': return 250;
            case 'ml': return 500;
            case 'oz': return 8;
            case 'lb': return 1;
            case 'fl_oz': return 8;
            case 'cup': return 1;
            default: return 1;
        }
    }

    /** Minimum allowed non-zero add quantity in the given unit (maps to >= ~1 g/ml). */
    function getMinQtyForUnit(unit) {
        const u = String(unit || '').trim().toLowerCase();
        const map = { g: 1, ml: 1, kg: 0.001, l: 0.001, lt: 0.001, oz: 0.05, lb: 0.01, fl_oz: 0.05, cup: 0.01, pz: 1, conf: 0.25 };
        return Object.prototype.hasOwnProperty.call(map, u) ? map[u] : 0.25;
    }

    /** Safety-guard upper threshold for manual edits (prevents unit-confusion typos). */
    function getLargeQtyLimitForUnit(unit) {
        const u = String(unit || '').trim().toLowerCase();
        const map = { conf: 50, pz: 200, g: 10000, ml: 10000, oz: 350, lb: 25, fl_oz: 350, cup: 45 };
        return Object.prototype.hasOwnProperty.call(map, u) ? map[u] : 500;
    }

    /**
     * Pure state transition for the product form's unit selector (`#pf-unit`).
     * Prevents bulk quantities (e.g. `500 g`, `1000 ml`, `16 oz`) from leaking into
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
            // Imperial bulk quantities like "2 lb" or "1.5 cup" are naturally < 10.
            const carryMin = isImperialUnit(prev) ? 0 : 10;
            if (curQty !== null && curQty > 0 && (!curConfSize || curQty >= carryMin)) {
                confSize = curQty;
                confUnit = prev;
            }
            qty = 1;
        } else if (fromBulk && next === 'pz') {
            // A bulk number like 500 g should not become 500 pieces; keep small counts (e.g. 2).
            const resetThreshold = isImperialUnit(prev) ? 8 : 20;
            if (curQty !== null && curQty >= resetThreshold) {
                qty = 1;
            }
        } else if (prev === 'conf' && toBulk) {
            // Restore the package size back into the bulk quantity when leaving `conf`.
            if (curConfSize !== null && curConfSize > 0) {
                if (curConfUnit && DISPLAY_UNIT_SPECS[curConfUnit] && DISPLAY_UNIT_SPECS[next]
                    && DISPLAY_UNIT_SPECS[curConfUnit].family === DISPLAY_UNIT_SPECS[next].family
                    && curConfUnit !== next) {
                    const canon = toCanonicalQuantity(curConfSize, curConfUnit);
                    const conv = fromCanonicalQuantity(canon.quantity, canon.unit, DISPLAY_UNIT_SPECS[next].system, { preferredUnit: next });
                    qty = conv.value;
                } else {
                    qty = curConfSize;
                }
            } else if ((curQty === null || curQty <= 5) && fallbackBulk !== null && fallbackBulk > 0) {
                qty = fallbackBulk;
            }
        } else if (fromBulk && toBulk) {
            // Converting between two units of the same family (e.g. oz <-> lb, fl_oz <-> cup).
            const prevSpec = DISPLAY_UNIT_SPECS[prev];
            const nextSpec = DISPLAY_UNIT_SPECS[next];
            if (curQty !== null && curQty > 0 && prevSpec && nextSpec && prevSpec.family === nextSpec.family) {
                const rawConverted = (curQty * prevSpec.factor) / nextSpec.factor;
                qty = nextSpec.system === 'imperial'
                    ? snapImperialValue(rawConverted, nextSpec.id)
                    : roundNormalizedQuantity(rawConverted, 'metric');
            }
        } else if (prev === 'pz' && toBulk) {
            // Switching from default `1 pz` to a bulk unit adopts the category's bulk suggestion.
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
    root.DISPLAY_UNIT_SPECS = DISPLAY_UNIT_SPECS;
    root.createQuantityParser = createQuantityParser;
    root.parseQuantityNumber = parseQuantityNumber;
    root.parseQuantityString = defaultParser.parse;
    root.detectUnitAndQuantity = defaultParser.detectUnitAndQuantity;
    root.computeProductFormUnitTransition = computeProductFormUnitTransition;
    root.normalizeUnitSystem = normalizeUnitSystem;
    root.isImperialUnit = isImperialUnit;
    root.isWeightOrVolumeUnit = isWeightOrVolumeUnit;
    root.canonicalUnitFor = canonicalUnitFor;
    root.getUnitSymbol = getUnitSymbol;
    root.getSelectableBulkUnits = getSelectableBulkUnits;
    root.snapImperialValue = snapImperialValue;
    root.formatDisplayNumber = formatDisplayNumber;
    root.toCanonicalQuantity = toCanonicalQuantity;
    root.fromCanonicalQuantity = fromCanonicalQuantity;
    root.convertBetweenBulkUnits = convertBetweenBulkUnits;
    root.getUnitStep = getUnitStep;
    root.getDefaultQtyForUnit = getDefaultQtyForUnit;
    root.getMinQtyForUnit = getMinQtyForUnit;
    root.getLargeQtyLimitForUnit = getLargeQtyLimitForUnit;
})(typeof globalThis !== 'undefined' ? globalThis : window);
