<?php
/**
 * Shopping list guards — prevent inflated consumption rates and € totals.
 *
 * Regression: location moves ([Spostamento]) must never count as consumption;
 * short-history bursts must not explode daily_rate; price totals cap per line/trip.
 */

/** Max € for a single shopping-list line in the estimated total. */
const SHOPPING_GUARD_MAX_LINE_EUR = 25.0;

/** Approximate value of 1 EUR, used only to convert the line cap to the household's currency. */
const SHOPPING_GUARD_EUR_RATES = [
    'EUR' => 1.0, 'USD' => 1.09, 'GBP' => 0.86, 'CHF' => 0.98, 'CAD' => 1.48, 'AUD' => 1.67, 'BRL' => 5.65,
    'JPY' => 168.0, 'SEK' => 11.3, 'NOK' => 11.5, 'DKK' => 7.45, 'PLN' => 4.33, 'CZK' => 25.2,
];

/** Max retail packs priced per line (one supermarket trip). */
const SHOPPING_GUARD_MAX_PRICE_PACKS = 3;

/**
 * Packs of ONE line the € estimate may buy — the trip, not the plan.
 *
 * The list's quantity is a QUANTITY horizon (30 days on a field pantry), so pricing it as-is
 * summed a full restock into one figure: «ca. €344» on the screensaver for 83 rows, with 1,4 kg
 * of coffee, 1 kg of cheese and three jars of jam per line. The household buys ONE pack of a
 * thing on Saturday, and that is what «Spesa stimata» has to mean.
 */
const SHOPPING_GUARD_TRIP_PACKS = 1;

/** A trip buys one of these when the pantry row never said how big the pack is (g / ml). */
const SHOPPING_GUARD_TRIP_UNKNOWN_G = 500.0;
const SHOPPING_GUARD_TRIP_UNKNOWN_ML = 1000.0;

/** Loose produce is sold by the piece: a bag, never the month's worth (11 apples → 6). */
const SHOPPING_GUARD_TRIP_PIECES = 6;

/** Absolute max conf packs suggested on the list (never "24 jars of passata"). */
const SHOPPING_GUARD_MAX_CONF_PACKS = 6;

/** Max pieces suggested per line (fruit/veg bags — higher than retail packs). */
const SHOPPING_GUARD_MAX_PIECES = 12;

/** Absolute daily consumption ceiling (household). */
const SHOPPING_GUARD_MAX_G_PER_DAY = 250.0;
const SHOPPING_GUARD_MAX_ML_PER_DAY = 2000.0;

/** Min calendar days when spreading short-history usage (anti-burst). */
const SHOPPING_GUARD_MIN_HISTORY_DAYS = 7.0;

/**
 * Urgency scale thresholds (uses per month).
 *
 * `ESSENTIAL` is the only thing that can wear the red badge when the shelf is empty
 * (twice a week or more): the salt, the oil, the milk. `HIGH` is a regular of the
 * kitchen, which goes orange. Below both a finished product is just "A breve" — a
 * badge that says everything is urgent says nothing.
 */
const SHOPPING_ESSENTIAL_USES_PER_MONTH = 8.0;
const SHOPPING_HIGH_USES_PER_MONTH = 4.0;

/**
 * "Rarely bought": one purchase ever (or none) below half a use a month.
 * Those rows move out of the list into the `suggested` strip.
 */
const SHOPPING_RARE_BUY_COUNT = 1;
const SHOPPING_RARE_USES_PER_MONTH = 0.5;

/**
 * "About to finish": a shelf this empty (a quarter of the usual purchase left) or a run-out
 * date inside the planning window. Those rows can never be *suggestions* — the household
 * needs them now, and Burro at 1% was living in the footnote.
 */
const SHOPPING_ABOUT_TO_FINISH_PCT = 25.0;

/**
 * Planning window (days) when the household never chose one AND no cycle can be measured.
 *
 * 30 is the neutral default the household expects; the moment there are enough real
 * shopping sessions to average, the inferred cycle wins (smartInferShoppingCycleDays).
 * Fresh produce is unaffected either way: sale_units.json caps it at a week.
 */
const SHOPPING_DEFAULT_PLAN_DAYS = 30;

/**
 * SQL fragment: transaction is real consumption/purchase — not a location move
 * or an undo restoration ([Undone]/[Annullato]), which must not count as buys/uses.
 */
function shoppingTxNotMoveNotesSql(string $notesExpr = 'notes'): string
{
    return "({$notesExpr} IS NULL OR ("
        . "{$notesExpr} NOT LIKE '[Spostamento]%'"
        . " AND {$notesExpr} NOT LIKE '[Undone]%'"
        . " AND {$notesExpr} NOT LIKE '[Annullato]%'"
        . '))';
}

/**
 * Fallback daily rate for products without 90d EWMA — spread over calendar days, not activity burst.
 */
function shoppingFallbackDailyRate(float $usage, float $daysSinceFirst): float
{
    if ($usage <= 0 || $daysSinceFirst >= 999) {
        return 0.0;
    }
    $effectiveDays = max(SHOPPING_GUARD_MIN_HISTORY_DAYS, $daysSinceFirst);
    return $usage / $effectiveDays;
}

/**
 * Unit words that count PACKS or PIECES, not a mass and not a volume.
 *
 * ONE vocabulary for a fact three places need: the daily-rate guard, the "a pack covers a
 * purchase" coverage rule and the typical-purchase cap. `conf` was missing from the rate guard,
 * and a gram log written as `conf` (597 "conf" of panna consumed, 86 "conf" per purchase) gave a
 * pack row a daily rate of tens of packs — «Panna da cucina» with SIX packs in the pantry read
 * «near_empty:6 · ends_in:0» and went back on the shopping list at every cron run.
 */
function shoppingUnitIsPack(string $unit): bool
{
    return in_array(mb_strtolower(trim($unit)), [
        'conf', 'pz', 'busta', 'buste', 'pacco', 'pacchi',
        'barattolo', 'barattoli', 'confezione', 'confezioni', 'pezzo', 'pezzi',
    ], true);
}

/**
 * Hard cap on daily consumption rate (g/ml/pz already sanitized elsewhere).
 */
function shoppingSanitizeDailyRate(
    float $dailyRate,
    string $unit,
    float $defQty,
    int $buyCount,
    float $totalBought,
    float $used30d,
    int $useCount,
    float $usesPerMonth
): float {
    if ($dailyRate <= 0) {
        return 0.0;
    }

    $u = strtolower(trim($unit));

    if (shoppingUnitIsPack($u)) {
        // A pack a day is already generous, and the usage frequency is the ceiling that matters:
        // without this branch a `conf` row had NO guard at all (the `pz` one skipped it), so one
        // gram-logged consumption made days_left read 0 and the row "urgent" forever.
        if ($useCount > 0 && $usesPerMonth > 0) {
            $cap = ($usesPerMonth / 30.0) * 1.2;
            $dailyRate = min($dailyRate, max(0.2, $cap));
        }
        return min($dailyRate, 1.5);
    }

    if (!in_array($u, ['g', 'ml', 'kg', 'l', 'lt'], true)) {
        return $dailyRate;
    }

    $isWeight = in_array($u, ['g', 'kg'], true);
    $absMax = $isWeight ? SHOPPING_GUARD_MAX_G_PER_DAY : SHOPPING_GUARD_MAX_ML_PER_DAY;
    if ($u === 'kg') {
        $dailyRate *= 1000.0;
    } elseif (in_array($u, ['l', 'lt'], true)) {
        $dailyRate *= 1000.0;
    }

    if ($used30d > 0) {
        $rate30 = $used30d / 30.0;
        $dailyRate = min($dailyRate, $rate30 * 2.0);
    }

    if ($buyCount > 0 && $totalBought > 0) {
        $avgPurchase = $totalBought / $buyCount;
        if ($avgPurchase >= 20) {
            $dailyRate = min($dailyRate, $avgPurchase / 2.0);
        }
    }

    if ($defQty >= 20) {
        $dailyRate = min($dailyRate, $defQty * 1.5);
    }

    return min($dailyRate, $absMax);
}

/**
 * Cap smart-shopping suggested qty so list badges stay realistic.
 *
 * @return array{quantity: ?float, unit: string}
 */
/** Cap smart-shopping period_usage so depleted biscuits never ask for hundreds of packs. */
function smartCapPeriodNeed(float $periodNeed, string $unit, float $defQty, string $pkgUnit, int $planDays): float
{
    if ($periodNeed <= 0.001) {
        return 0.0;
    }
    $capped = shoppingCapSuggestedQty($periodNeed, $unit, $defQty, $pkgUnit, $planDays);
    return min($periodNeed, (float)($capped['quantity'] ?? $periodNeed));
}

/**
 * Convert a stock/TX quantity into retail-pack count for a shopping_name family.
 *
 * Families mix unit=g rows (250 g butter) with unit=conf rows (0.65 packs). Summing
 * raw quantities treated "250 g used" as "250 packs" and re-suggested butter/tuna
 * the household already had. When $familyPackSize is the representative conf
 * package (e.g. 250 g), grams and gram-as-conf write-offs become pack fractions.
 */
function shoppingQtyToConfPacks(
    float $qty,
    string $unit,
    float $defQty,
    string $pkgUnit,
    float $familyPackSize
): float {
    if ($qty <= 0.0) {
        return 0.0;
    }
    $u = strtolower(trim($unit));
    $pu = strtolower(trim($pkgUnit));
    $pack = $familyPackSize;
    if ($pack < 20.0 && $defQty >= 20.0 && ($pu === '' || in_array($pu, ['g', 'ml', 'kg', 'l', 'lt'], true))) {
        $pack = $defQty;
        if (in_array($pu, ['kg', 'l', 'lt'], true)) {
            $pack *= 1000.0;
        }
    }

    if ($u === 'conf' || $u === 'pz') {
        // Whole jar logged as grams on a conf product (Passata used=690, def=690).
        if ($pack >= 20.0 && $qty > 3.0 && $qty >= $pack * 0.4) {
            return $qty / $pack;
        }
        return $qty;
    }
    if ($pack < 20.0) {
        return $qty;
    }
    if ($u === 'g' || $u === 'ml') {
        return $qty / $pack;
    }
    if ($u === 'kg' || $u === 'l' || $u === 'lt') {
        return ($qty * 1000.0) / $pack;
    }
    return $qty;
}

/** Representative package size (g/ml) for a conf/pz family — largest sane defQty wins. */
function shoppingFamilyPackSize(array $famRows): float
{
    $best = 0.0;
    foreach ($famRows as $fr) {
        $unit = strtolower(trim((string)($fr['unit'] ?? '')));
        $def = (float)($fr['default_quantity'] ?? 0);
        $pu = strtolower(trim((string)($fr['package_unit'] ?? '')));
        if ($def < 20.0) {
            continue;
        }
        if (in_array($unit, ['conf', 'pz'], true) || in_array($pu, ['g', 'ml', 'kg', 'l', 'lt'], true)) {
            $size = $def;
            if (in_array($pu, ['kg', 'l', 'lt'], true)) {
                $size *= 1000.0;
            }
            if ($size > $best) {
                $best = $size;
            }
        }
    }
    return $best;
}

function shoppingCapSuggestedQty(
    ?float $qty,
    string $unit,
    float $defQty,
    string $pkgUnit,
    int $planDays
): array {
    if ($qty === null || $qty <= 0) {
        return ['quantity' => $qty, 'unit' => $unit];
    }

    $u = strtolower(trim($unit));
    $pu = strtolower(trim($pkgUnit));
    $planDays = max(1, min($planDays, 31));

    if ($u === 'g' || $u === 'ml') {
        $pack = ($defQty >= 20 && ($pu === '' || $pu === $u)) ? $defQty : ($u === 'ml' ? 1000.0 : 500.0);
        $maxByPack = $pack * SHOPPING_GUARD_MAX_PRICE_PACKS;
        $perDay = ($u === 'ml' ? 500.0 : 200.0);
        $maxByPlan = $perDay * min($planDays, 7);
        return ['quantity' => min($qty, $maxByPack, $maxByPlan), 'unit' => $u];
    }

    if ($u === 'conf') {
        // Household trip: ~1 pack/week of a staple, hard-capped — never planDays×2.
        $maxConf = max(
            SHOPPING_GUARD_MAX_PRICE_PACKS,
            min(SHOPPING_GUARD_MAX_CONF_PACKS, (int) ceil($planDays / 7))
        );
        return ['quantity' => min($qty, (float) $maxConf), 'unit' => $u];
    }

    if ($u === 'pz') {
        $maxPz = max(SHOPPING_GUARD_MAX_PRICE_PACKS, min(SHOPPING_GUARD_MAX_PIECES, (int) ceil($planDays * 1.5)));
        return ['quantity' => min($qty, (float) $maxPz), 'unit' => $u];
    }

    return ['quantity' => $qty, 'unit' => $unit];
}

/**
 * Cap qty used for € price estimation (one trip, not full restock).
 *
 * This is the ONE rule the list total follows — the server (`_resolveShoppingPriceItem`,
 * `_computeAllShoppingPrices`) and the browser (`_capPricePayloadQty`) both call it, so the
 * figure on the Spesa page, on the dashboard and on the screensaver can never disagree.
 *
 * @return array{quantity: float, unit: string}
 */
function shoppingCapPriceQty(float $qty, string $unit, float $defQty, string $pkgUnit): array
{
    if ($qty <= 0) {
        return ['quantity' => max(1.0, $qty), 'unit' => $unit];
    }
    $u = strtolower(trim($unit));
    $pu = strtolower(trim($pkgUnit));
    if ($u === 'g' || $u === 'ml') {
        // The pack the household actually picks up: the product's own size when the pantry row
        // says it (defQty 1000 g of coffee = one bag), else a normal retail pack.
        $pack = ($defQty >= 20.0 && ($pu === '' || $pu === $u))
            ? $defQty
            : ($u === 'ml' ? SHOPPING_GUARD_TRIP_UNKNOWN_ML : SHOPPING_GUARD_TRIP_UNKNOWN_G);
        return ['quantity' => min($qty, $pack), 'unit' => $u];
    }
    if ($u === 'conf') {
        return ['quantity' => min($qty, (float)SHOPPING_GUARD_TRIP_PACKS), 'unit' => $u];
    }
    if ($u === 'pz') {
        return ['quantity' => min($qty, (float)SHOPPING_GUARD_TRIP_PIECES), 'unit' => $u];
    }
    return ['quantity' => $qty, 'unit' => $unit];
}

/**
 * Cap a single line total at the equivalent of SHOPPING_GUARD_MAX_LINE_EUR; log when clamped.
 * A currency without a known rate is not capped: 25 of an unknown unit may be a few cents.
 */
function shoppingGuardLineTotal(?float $lineTotal, string $name, string $currency): ?float
{
    $rate = SHOPPING_GUARD_EUR_RATES[strtoupper(trim($currency))] ?? null;
    if ($lineTotal === null || $lineTotal <= 0 || $rate === null) {
        return $lineTotal;
    }
    $cap = round(SHOPPING_GUARD_MAX_LINE_EUR * $rate, 2);
    if ($lineTotal > $cap) {
        EverLog::warn('shopping_guard_line_clamped', [
            'name'     => $name,
            'was'      => round($lineTotal, 2),
            'cap'      => $cap,
            'currency' => $currency,
        ]);
        return $cap;
    }
    return $lineTotal;
}

/** Re-sum list total after per-line caps (mutates $prices entries). */
function shoppingGuardApplyLineTotals(array &$prices): float
{
    $total = 0.0;
    foreach ($prices as $name => &$entry) {
        if (!is_array($entry)) {
            continue;
        }
        $est = $entry['estimated_total'] ?? null;
        if ($est === null) {
            continue;
        }
        $est = shoppingGuardLineTotal((float) $est, (string) $name, (string) ($entry['currency'] ?? 'EUR'));
        $entry['estimated_total'] = $est;
        if ($est !== null && !empty($entry['currency'])) {
            $entry['estimated_total_label'] = _formatPrice($est, $entry['currency']);
        }
        $total += $est ?? 0.0;
    }
    unset($entry);
    return round($total, 2);
}
