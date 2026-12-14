/**
 * EverShelf core — modular, data-driven culinary recipe unit translator.
 *
 * Translates any recipe measurement unit (tbsp, tsp, cup, oz, lb, fl oz, ml, l,
 * g, kg, pinch, dash, plus localized IT/FR/ES/DE/ZH spoon & cup names) into the
 * pantry product's storage unit (`g`, `ml`, `pz`, or `conf`).
 *
 * Zero DOM dependencies; works identically in browser and Node tests.
 */
(function (root) {
    'use strict';

    /**
     * Declarative recipe unit table.
     * - family: 'mass' (base g) | 'volume' (base ml) | 'count' (base pz)
     * - factor: multiplier to convert 1 unit into canonical base (g, ml, or pz)
     */
    const RECIPE_UNIT_SPECS = Object.freeze([
        // Mass -> g
        Object.freeze({ id: 'kg', family: 'mass', factor: 1000, aliases: Object.freeze(['kg', 'kgs', 'kilo', 'kilos', 'kilogram', 'kilograms', 'kilogramme', 'kilogrammes', 'chilogrammo', 'chilogrammi', '千克', '公斤']) }),
        Object.freeze({ id: 'g', family: 'mass', factor: 1, aliases: Object.freeze(['g', 'gr', 'gm', 'gms', 'gram', 'grams', 'gramme', 'grammes', 'grammo', 'grammi', '克']) }),
        Object.freeze({ id: 'mg', family: 'mass', factor: 0.001, aliases: Object.freeze(['mg', 'milligram', 'milligrams', 'milligrammo', 'milligrammi', '毫克']) }),
        Object.freeze({ id: 'lb', family: 'mass', factor: 453.59237, aliases: Object.freeze(['lb', 'lbs', 'pound', 'pounds', 'libbra', 'libbre', '磅']) }),
        Object.freeze({ id: 'oz', family: 'mass', factor: 28.349523125, aliases: Object.freeze(['oz', 'ozs', 'ounce', 'ounces', 'oncia', 'once', '盎司']) }),

        // Volume -> ml (US culinary standard: 1 tsp = 4.9289 ml, 1 tbsp = 14.7868 ml, 1 cup = 236.588 ml)
        Object.freeze({ id: 'l', family: 'volume', factor: 1000, aliases: Object.freeze(['l', 'lt', 'ltr', 'ltrs', 'liter', 'liters', 'litre', 'litres', 'litro', 'litri', '升']) }),
        Object.freeze({ id: 'dl', family: 'volume', factor: 100, aliases: Object.freeze(['dl', 'deciliter', 'deciliters', 'decilitre', 'decilitres']) }),
        Object.freeze({ id: 'cl', family: 'volume', factor: 10, aliases: Object.freeze(['cl', 'centiliter', 'centiliters', 'centilitre', 'centilitres']) }),
        Object.freeze({ id: 'ml', family: 'volume', factor: 1, aliases: Object.freeze(['ml', 'milliliter', 'milliliters', 'millilitre', 'millilitres', 'millilitro', 'millilitri', '毫升']) }),
        Object.freeze({ id: 'gal', family: 'volume', factor: 3785.411784, aliases: Object.freeze(['gal', 'gals', 'gallon', 'gallons']) }),
        Object.freeze({ id: 'qt', family: 'volume', factor: 946.352946, aliases: Object.freeze(['qt', 'qts', 'quart', 'quarts']) }),
        Object.freeze({ id: 'pt', family: 'volume', factor: 473.176473, aliases: Object.freeze(['pt', 'pts', 'pint', 'pints']) }),
        Object.freeze({ id: 'cup', family: 'volume', factor: 236.5882365, aliases: Object.freeze(['c', 'cup', 'cups', 'tazza', 'tazze', 'tasse', 'tassen', 'taza', 'tazas', '杯']) }),
        Object.freeze({ id: 'fl_oz', family: 'volume', factor: 29.5735295625, aliases: Object.freeze(['fl oz', 'fl. oz', 'fl.oz', 'floz', 'fluid oz', 'fluid ounce', 'fluid ounces']) }),
        Object.freeze({ id: 'tbsp', family: 'volume', factor: 14.7867648, aliases: Object.freeze(['tbsp', 'tbsps', 'tbs', 'tb', 'tablespoon', 'tablespoons', 'cucchiaio', 'cucchiai', 'cucharada', 'cucharadas', 'cuillère à soupe', 'cuillères à soupe', 'cs', 'el', 'esslöffel', '汤匙', '大匙']) }),
        Object.freeze({ id: 'tsp', family: 'volume', factor: 4.9289216, aliases: Object.freeze(['tsp', 'tsps', 'teaspoon', 'teaspoons', 'cucchiaino', 'cucchiaini', 'cucharadita', 'cucharaditas', 'cuillère à café', 'cuillères à café', 'cc', 'tl', 'teelöffel', '茶匙', '小匙']) }),
        Object.freeze({ id: 'dash', family: 'volume', factor: 0.62, aliases: Object.freeze(['dash', 'dashes', 'spruzzata']) }),
        Object.freeze({ id: 'pinch', family: 'volume', factor: 0.31, aliases: Object.freeze(['pinch', 'pinches', 'pizzico', 'pizzichi', 'pincée', 'pizca', 'prise', '少许']) }),

        // Count -> pz
        Object.freeze({ id: 'pz', family: 'count', factor: 1, aliases: Object.freeze(['pz', 'pc', 'pcs', 'piece', 'pieces', 'pezzo', 'pezzi', 'unit', 'units', 'whole', 'clove', 'cloves', 'spicchio', 'spicchi', 'slice', 'slices', 'fetta', 'fette', 'stick', 'sticks', 'stalk', 'stalks', 'sprig', 'sprigs', 'head', 'heads', 'bunch', 'bunches', 'leaf', 'leaves', '个', '颗', '片', '瓣']) }),
        Object.freeze({ id: 'conf', family: 'count', factor: 1, aliases: Object.freeze(['conf', 'pack', 'packs', 'package', 'packages', 'pkg', 'can', 'cans', 'tin', 'tins', 'jar', 'jars', 'bottle', 'bottles', 'bag', 'bags', 'box', 'boxes', 'confezione', 'confezioni']) }),
    ]);

    /**
     * Culinary density table (grams per millilitre) for cross-family conversions
     * (e.g. "1 cup all-purpose flour" -> 120 g, "1 tbsp honey" -> 21 g).
     * Ordered most-specific phrase first. Fallback is 1.0 (water-equivalent).
     */
    const CULINARY_DENSITIES_G_PER_ML = Object.freeze([
        Object.freeze({ match: ['powdered sugar', 'icing sugar', 'confectioners sugar', 'zucchero a velo'], gPerMl: 0.51 }),
        Object.freeze({ match: ['brown sugar', 'zucchero di canna'], gPerMl: 0.90 }),
        Object.freeze({ match: ['sugar', 'zucchero', 'sucre', 'azúcar', 'zucker', '糖'], gPerMl: 0.85 }),
        Object.freeze({ match: ['cocoa', 'cacao', '可可'], gPerMl: 0.42 }),
        Object.freeze({ match: ['cornstarch', 'potato starch', 'tapioca starch', 'starch', 'amido', 'fecola', '淀粉'], gPerMl: 0.54 }),
        Object.freeze({ match: ['flour', 'farina', 'farine', 'harina', 'mehl', '面粉'], gPerMl: 0.51 }),
        Object.freeze({ match: ['oats', 'oatmeal', 'avena', 'haferflocken', '燕麦'], gPerMl: 0.38 }),
        Object.freeze({ match: ['rice', 'riso', 'riz', 'arroz', 'reis', '米'], gPerMl: 0.78 }),
        Object.freeze({ match: ['honey', 'syrup', 'miele', 'sciroppo', 'miel', 'honig', '蜂蜜', '糖浆'], gPerMl: 1.42 }),
        Object.freeze({ match: ['peanut butter', 'almond butter', 'tahini'], gPerMl: 1.08 }),
        Object.freeze({ match: ['butter', 'burro', 'beurre', 'mantequilla', '黄油'], gPerMl: 0.96 }),
        Object.freeze({ match: ['oil', 'olio', 'huile', 'aceite', 'öl', '油'], gPerMl: 0.92 }),
        Object.freeze({ match: ['baking powder', 'baking soda', 'lievito', 'bicarbonato'], gPerMl: 0.95 }),
        Object.freeze({ match: ['salt', 'sale', 'sel', 'sal', 'salz', '盐'], gPerMl: 1.20 }),
        Object.freeze({ match: ['milk', 'cream', 'yogurt', 'latte', 'panna', '牛奶'], gPerMl: 1.03 }),
        Object.freeze({ match: ['soy sauce', 'vinegar', 'sauce', 'salsa', '酱油', '醋'], gPerMl: 1.05 }),
        Object.freeze({ match: ['powder', 'spice', 'cinnamon', 'paprika', 'cumin', 'ginger', 'garlic powder', 'onion powder'], gPerMl: 0.55 }),
    ]);

    function normalizeKey(raw) {
        return String(raw || '').toLowerCase().replace(/\./g, '').replace(/\s+/g, ' ').trim();
    }

    function createRecipeUnitConverter(unitSpecs, densities) {
        const specs = Array.isArray(unitSpecs) ? unitSpecs : RECIPE_UNIT_SPECS;
        const densityTable = Array.isArray(densities) ? densities : CULINARY_DENSITIES_G_PER_ML;
        const aliasMap = new Map();

        for (const spec of specs) {
            for (const alias of spec.aliases) {
                const k = normalizeKey(alias);
                if (k && !aliasMap.has(k)) aliasMap.set(k, spec);
            }
        }

        function lookupUnit(rawUnit) {
            const k = normalizeKey(rawUnit);
            return k ? (aliasMap.get(k) || null) : null;
        }

        function estimateDensity(foodName) {
            const lower = String(foodName || '').toLowerCase();
            if (lower) {
                for (const entry of densityTable) {
                    for (const kw of entry.match) {
                        if (lower.includes(kw)) return entry.gPerMl;
                    }
                }
            }
            return 1.0;
        }

        function roundClean(val) {
            if (!Number.isFinite(val) || val <= 0) return 0;
            if (val >= 100) return Math.round(val);
            if (val >= 10) return Math.round(val * 10) / 10;
            return Math.round(val * 100) / 100;
        }

        /**
         * Parse numeric recipe quantities including simple fractions ("1/2", "1 1/2", "2.5", "1,5").
         */
        function parseRecipeAmount(raw) {
            if (raw == null) return null;
            if (typeof raw === 'number') return Number.isFinite(raw) && raw > 0 ? raw : null;
            const s = String(raw).trim()
                .replace(/¼/g, ' 0.25').replace(/½/g, ' 0.5').replace(/¾/g, ' 0.75')
                .replace(/⅓/g, ' 0.333').replace(/⅔/g, ' 0.667').replace(/⅛/g, ' 0.125')
                .trim();
            if (!s) return null;
            // Mixed fraction: "1 1/2"
            const mixed = s.match(/^(\d+)\s+(\d+)\s*\/\s*(\d+)$/);
            if (mixed && Number(mixed[3]) > 0) {
                return Number(mixed[1]) + (Number(mixed[2]) / Number(mixed[3]));
            }
            // Simple fraction: "1/2"
            const frac = s.match(/^(\d+)\s*\/\s*(\d+)$/);
            if (frac && Number(frac[2]) > 0) {
                return Number(frac[1]) / Number(frac[2]);
            }
            // Mixed decimal from unicode fraction: "1 0.5"
            const parts = s.split(/\s+/);
            if (parts.length === 2 && !Number.isNaN(Number(parts[0])) && !Number.isNaN(Number(parts[1]))) {
                const sum = Number(parts[0]) + Number(parts[1]);
                return sum > 0 ? sum : null;
            }
            const n = parseFloat(s.replace(',', '.'));
            return Number.isFinite(n) && n > 0 ? n : null;
        }

        /**
         * Translate a recipe quantity + unit into the pantry product's storage unit.
         *
         * @returns {{ amount: number, unit: string, translated: boolean, estimated: boolean, note: string }}
         */
        function translate(rawAmount, fromUnit, toUnit, options) {
            const opts = options || {};
            const factor = Number(opts.scaleFactor) > 0 ? Number(opts.scaleFactor) : 1;
            const foodName = String(opts.foodName || '');
            const stockQty = typeof opts.stockQty === 'number' ? opts.stockQty : null;
            const pkgSize = Number(opts.packageSize) > 0 ? Number(opts.packageSize) : 0;
            const pkgUnit = String(opts.packageUnit || '');

            const baseAmt = parseRecipeAmount(rawAmount);
            const scaled = baseAmt !== null ? baseAmt * factor : 1;
            const targetUnit = String(toUnit || 'pz').trim() || 'pz';
            const fromSpec = lookupUnit(fromUnit);
            const toSpec = lookupUnit(targetUnit);

            let result = scaled;
            let translated = false;
            let estimated = false;
            let note = '';

            if (fromSpec && toSpec) {
                if (fromSpec.id === toSpec.id) {
                    result = scaled;
                } else if (fromSpec.family === toSpec.family && (fromSpec.family === 'mass' || fromSpec.family === 'volume')) {
                    // Exact same-family conversion (e.g. 2 tbsp -> 29.6 ml, 1 lb -> 454 g)
                    result = (scaled * fromSpec.factor) / toSpec.factor;
                    translated = true;
                } else if (fromSpec.family === 'volume' && toSpec.family === 'mass') {
                    // Culinary volume -> mass using food density (e.g. 1 cup flour -> 120 g)
                    const ml = scaled * fromSpec.factor;
                    const density = estimateDensity(foodName);
                    result = (ml * density) / toSpec.factor;
                    translated = true;
                    estimated = true;
                    note = `~${density} g/ml`;
                } else if (fromSpec.family === 'mass' && toSpec.family === 'volume') {
                    // Culinary mass -> volume using food density
                    const grams = scaled * fromSpec.factor;
                    const density = estimateDensity(foodName);
                    result = (grams / density) / toSpec.factor;
                    translated = true;
                    estimated = true;
                    note = `~${density} g/ml`;
                } else if (toSpec.id === 'conf' && pkgSize > 0 && pkgUnit) {
                    const sub = translate(scaled, fromUnit, pkgUnit, { foodName, scaleFactor: 1 });
                    result = sub.amount / pkgSize;
                    translated = true;
                    estimated = sub.estimated;
                } else if (toSpec.id === 'conf' && fromSpec.id !== 'conf') {
                    result = 1;
                    estimated = true;
                }
            } else if (normalizeKey(targetUnit) === 'conf' && normalizeKey(fromUnit) !== 'conf') {
                result = 1;
                estimated = true;
            }

            result = roundClean(result);
            if (!(result > 0)) result = 1;
            if (stockQty !== null && stockQty > 0 && result > stockQty) {
                result = roundClean(stockQty);
            }

            return {
                amount: result,
                unit: targetUnit,
                translated,
                estimated,
                note,
            };
        }

        return Object.freeze({
            specs,
            densities: densityTable,
            lookupUnit,
            estimateDensity,
            parseRecipeAmount,
            translate,
        });
    }

    const defaultConverter = createRecipeUnitConverter(RECIPE_UNIT_SPECS, CULINARY_DENSITIES_G_PER_ML);

    root.RECIPE_UNIT_SPECS = RECIPE_UNIT_SPECS;
    root.CULINARY_DENSITIES_G_PER_ML = CULINARY_DENSITIES_G_PER_ML;
    root.createRecipeUnitConverter = createRecipeUnitConverter;
    root.translateRecipeUnit = defaultConverter.translate;
    root.parseRecipeAmount = defaultConverter.parseRecipeAmount;
})(typeof globalThis !== 'undefined' ? globalThis : window);
