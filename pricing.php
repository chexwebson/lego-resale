<?php
declare(strict_types=1);
// Single source of truth for Ask / Target / Minimum. Used by api.php and pov_queue.php.
require_once __DIR__ . '/config.php';

const PRICE_ASK_BASE    = 1.06; // includes marketplace negotiation buffer
const PRICE_TARGET_BASE = 0.96;
const PRICE_MIN_BASE    = 0.86;

/** New-condition units price against new-set market data; everything else prices as used. */
function unit_is_new_condition(array $unit): bool {
    return ($unit['sealed_status'] ?? '') === 'sealed' || ($unit['condition_state'] ?? '') === 'new';
}

function unit_condition_group(array $unit): string {
    return unit_is_new_condition($unit) ? 'new' : 'used';
}

/** BrickLink POV condition code that matches the unit. */
function unit_pov_condition(array $unit): string {
    return unit_is_new_condition($unit) ? 'N' : 'U';
}

/** Rounding step scales with price so cheap sets don't collapse onto the same $5 value. */
function price_round(float $n): float {
    if ($n <= 0) return 0.0;
    $step = $n < 25 ? 1 : ($n < 500 ? 5 : 10);
    return max(1.0, round($n / $step) * $step);
}

function latest_valuation_row(PDO $pdo, string $unitId): ?array {
    $s = $pdo->prepare("SELECT * FROM valuations WHERE unit_id=? ORDER BY observed_at DESC, rowid DESC LIMIT 1");
    $s->execute([$unitId]);
    return $s->fetch() ?: null;
}

function get_set_price_override(PDO $pdo, string $setNum, string $group): ?array {
    $s = $pdo->prepare("SELECT * FROM set_price_overrides WHERE set_num=? AND condition_group=?");
    $s->execute([$setNum, $group]);
    return $s->fetch() ?: null;
}

/**
 * Compute pricing for one unit. Returns ['ok'=>true, ...] or ['ok'=>false,'error'=>...].
 * Does not write anything.
 */
function compute_unit_pricing(PDO $pdo, string $unitId): array {
    $u = $pdo->prepare("SELECT * FROM inventory_units WHERE unit_id=?");
    $u->execute([$unitId]);
    $unit = $u->fetch();
    if (!$unit) return ['ok' => false, 'error' => 'Unit not found.'];

    $v = latest_valuation_row($pdo, $unitId);
    $group = unit_condition_group($unit);
    $ov = $unit['catalog_set_num'] ? get_set_price_override($pdo, $unit['catalog_set_num'], $group) : null;
    $exp = [];

    // 1. Market reference — matched to the unit's condition.
    $market = null;
    if ($ov && $ov['market_reference'] !== null) {
        $market = (float)$ov['market_reference'];
        $exp[] = 'Market reference (set override, ' . $group . '): $' . number_format($market, 2);
    } elseif ($v) {
        $primary = $group === 'new' ? 'whole_new' : 'whole_used';
        $fallback = $group === 'new' ? 'whole_used' : 'whole_new';
        if ($v[$primary] !== null) {
            $market = (float)$v[$primary];
            $exp[] = 'Whole-set ' . $group . ' reference: $' . number_format($market, 2);
        } elseif ($v[$fallback] !== null) {
            $market = (float)$v[$fallback];
            $exp[] = 'Whole-set reference: $' . number_format($market, 2) . ' (WARNING: ' . $group . ' value missing, using ' . str_replace('whole_', '', $fallback) . ')';
        }
    }

    $hasAllOverrides = $ov && $ov['ask_price'] !== null && $ov['target_price'] !== null && $ov['minimum_price'] !== null;
    if ($market === null && !$hasAllOverrides) {
        return ['ok' => false, 'error' => $v ? 'Whole-set market reference missing.' : 'Add a valuation first.'];
    }

    // 2. Formula prices.
    $ratio = null; $povPremium = 0.0; $conditionAdj = 0.0;
    $ask = $target = $min = null;
    if ($market !== null && $market > 0) {
        $pov = ($v && $v['part_out_sold'] !== null) ? (float)$v['part_out_sold'] : null;
        $ratio = $pov ? $pov / $market : null;
        if ($ratio !== null) {
            if ($ratio >= 3.0) $povPremium = .25; elseif ($ratio >= 2.5) $povPremium = .20; elseif ($ratio >= 2.0) $povPremium = .15;
            elseif ($ratio >= 1.5) $povPremium = .09; elseif ($ratio >= 1.2) $povPremium = .04;
        }
        if (in_array($unit['box_condition'], ['worn', 'damaged'], true)) $conditionAdj = $unit['box_condition'] === 'damaged' ? -.06 : -.03;
        if ($unit['condition_state'] === 'damaged') $conditionAdj -= .08;

        $ask    = price_round($market * (PRICE_ASK_BASE + $povPremium + $conditionAdj));
        $target = price_round($market * (PRICE_TARGET_BASE + $povPremium * .55 + $conditionAdj));
        $min    = price_round($market * (PRICE_MIN_BASE + $povPremium * .30 + $conditionAdj));
        // A computed floor never exceeds the market reference itself.
        if ($min > $market) $min = floor($market);

        $exp[] = $ratio !== null ? 'Sold-based POV ratio: ' . number_format($ratio, 2) . 'x' : 'POV unavailable: neutral support';
        $exp[] = 'POV ask support: +' . round($povPremium * 100) . '%';
        $exp[] = 'Condition adjustment: ' . round($conditionAdj * 100) . '%';
        $exp[] = 'Marketplace negotiation buffer included in ask.';
    }

    // 3. Per-set price overrides win over the formula.
    $overridden = [];
    if ($ov) {
        if ($ov['target_price'] !== null) { $target = (float)$ov['target_price']; $overridden[] = 'target'; }
        if ($ov['minimum_price'] !== null) { $min = (float)$ov['minimum_price']; $overridden[] = 'minimum'; }
        if ($ov['ask_price'] !== null) { $ask = (float)$ov['ask_price']; $overridden[] = 'ask'; }
        elseif ($ov['target_price'] !== null) {
            // Keep the normal negotiation buffer above an overridden target.
            $ask = price_round($target * PRICE_ASK_BASE / PRICE_TARGET_BASE);
        }
        if ($overridden) $exp[] = 'Set override applied (' . $group . '): ' . implode(', ', $overridden) . ($ov['notes'] ? ' — ' . $ov['notes'] : '');
    }

    // 4. Always Minimum <= Target <= Ask. Values you overrode win; computed ones move to fit.
    $isOv = fn(string $k) => in_array($k, $overridden, true);
    if ($ask < $target) { if ($isOv('ask') && !$isOv('target')) $target = $ask; else $ask = $target; }
    if ($target < $min) { if ($isOv('minimum') && !$isOv('target')) $target = $min; else $min = $target; }
    if ($ask < $target) $ask = $target;

    // 5. BrickEconomy sanity check: shown and flagged, never changes the numbers.
    $warnings = [];
    if ($unit['catalog_set_num']) {
        $b = $pdo->prepare("SELECT * FROM be_cache WHERE set_num=? AND last_error IS NULL");
        $b->execute([$unit['catalog_set_num']]);
        if ($be = $b->fetch()) {
            if ($group === 'used' && $be['used_low'] !== null && $be['used_high'] !== null) {
                $lo = (float)$be['used_low']; $hi = (float)$be['used_high'];
                $exp[] = 'BrickEconomy used range: $' . number_format($lo, 2) . '–$' . number_format($hi, 2);
                if ($min < $lo) $warnings[] = 'Minimum $' . number_format($min, 2) . ' is below BrickEconomy used low $' . number_format($lo, 2) . '.';
                if ($ask > $hi) $warnings[] = 'Ask $' . number_format($ask, 2) . ' is above BrickEconomy used high $' . number_format($hi, 2) . '.';
            } elseif ($group === 'new' && $be['value_new'] !== null) {
                $exp[] = 'BrickEconomy new value: $' . number_format((float)$be['value_new'], 2);
                if ($min < (float)$be['value_new'] * 0.80) $warnings[] = 'Minimum is more than 20% under BrickEconomy new value.';
            }
        }
    }
    foreach ($warnings as $w) $exp[] = '⚠ ' . $w;

    return [
        'ok' => true, 'unit_id' => $unitId, 'valuation_id' => $v['valuation_id'] ?? null,
        'market_reference' => $market, 'pov_ratio' => $ratio,
        'ask_price' => $ask, 'target_price' => $target, 'minimum_price' => $min,
        'strategy' => $overridden ? 'set_override' : 'sell_complete', 'explanation' => $exp, 'warnings' => $warnings,
    ];
}

/** Compute and store a new pricing recommendation. */
function save_unit_pricing(PDO $pdo, string $unitId): array {
    $r = compute_unit_pricing($pdo, $unitId);
    if (!$r['ok']) return $r;
    $r['pricing_id'] = uuidv4();
    $pdo->prepare("INSERT INTO pricing_recommendations(pricing_id,unit_id,valuation_id,calculated_at,market_reference,pov_ratio,ask_price,target_price,minimum_price,strategy,explanation_json)
                   VALUES(?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$r['pricing_id'], $unitId, $r['valuation_id'], now_iso(), $r['market_reference'], $r['pov_ratio'],
                   $r['ask_price'], $r['target_price'], $r['minimum_price'], $r['strategy'], json_encode($r['explanation'])]);
    return $r;
}

/** Reprice every active unit of a set (optionally only one condition group). Returns count repriced. */
function reprice_set(PDO $pdo, string $setNum, ?string $group = null): int {
    $s = $pdo->prepare("SELECT * FROM inventory_units WHERE catalog_set_num=? AND status IN ('available','listed','reserved')");
    $s->execute([$setNum]);
    $n = 0;
    foreach ($s->fetchAll() as $unit) {
        if ($group !== null && unit_condition_group($unit) !== $group) continue;
        if (save_unit_pricing($pdo, $unit['unit_id'])['ok']) $n++;
    }
    return $n;
}
