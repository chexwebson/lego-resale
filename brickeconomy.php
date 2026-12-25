<?php
declare(strict_types=1);
// BrickEconomy integration: one API call per unique set, cached for a week, hard daily budget.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/pricing.php';

if (!defined('BE_API_BASE')) define('BE_API_BASE', 'https://www.brickeconomy.com/api/v1/set/');
const BE_DAILY_BUDGET = 90;          // BrickEconomy allows 100/day (resets 00:00 UTC); keep 10 spare.
const BE_CACHE_TTL_DAYS = 7;         // values are model estimates that move slowly
const BE_MIN_SECONDS_BETWEEN = 2.5;  // stays well under 30 requests/minute

function be_api_key(PDO $pdo): ?string {
    if (defined('BRICKECONOMY_API_KEY') && BRICKECONOMY_API_KEY !== '') return BRICKECONOMY_API_KEY;
    $s = $pdo->query("SELECT meta_value FROM app_meta WHERE meta_key='brickeconomy_api_key'");
    $k = $s ? $s->fetchColumn() : false;
    return ($k !== false && $k !== '') ? (string)$k : null;
}

function be_today(): string { return gmdate('Y-m-d'); }

function be_usage(PDO $pdo): array {
    $s = $pdo->prepare("SELECT * FROM be_usage WHERE day=?");
    $s->execute([be_today()]);
    $r = $s->fetch() ?: ['day' => be_today(), 'calls' => 0, 'exhausted' => 0, 'last_call_at' => null];
    $r['calls'] = (int)$r['calls']; $r['exhausted'] = (int)$r['exhausted'];
    $r['budget'] = BE_DAILY_BUDGET;
    $r['remaining'] = $r['exhausted'] ? 0 : max(0, BE_DAILY_BUDGET - $r['calls']);
    $r['resets_at_utc'] = gmdate('Y-m-d', strtotime('+1 day')) . 'T00:00:00Z';
    return $r;
}

function be_count_call(PDO $pdo): void {
    $pdo->prepare("INSERT INTO be_usage(day,calls,exhausted,last_call_at) VALUES(?,1,0,?)
                   ON CONFLICT(day) DO UPDATE SET calls=calls+1,last_call_at=excluded.last_call_at")
        ->execute([be_today(), (string)microtime(true)]);
}

/** Fetch one set from BrickEconomy. Throws on failure. Counts against the daily budget. */
function be_fetch_set(PDO $pdo, string $setNum): array {
    $key = be_api_key($pdo);
    if (!$key) throw new RuntimeException('BrickEconomy API key not set.');
    $u = be_usage($pdo);
    if ($u['remaining'] <= 0) throw new RuntimeException('BrickEconomy daily budget used up (' . $u['calls'] . ' calls). Resets ' . $u['resets_at_utc'] . '.');
    if ($u['last_call_at']) {
        $wait = BE_MIN_SECONDS_BETWEEN - (microtime(true) - (float)$u['last_call_at']);
        if ($wait > 0) usleep((int)($wait * 1e6));
    }
    be_count_call($pdo); // count before the request so a crash can never under-count

    $ch = curl_init(BE_API_BASE . rawurlencode($setNum) . '?currency=USD');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'x-apikey: ' . $key],
        CURLOPT_USERAGENT => 'LEGO-Resale/' . APP_VERSION,
    ]);
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = curl_error($ch); curl_close($ch);
    if ($body === false) throw new RuntimeException("BrickEconomy request failed: $err");
    if ($code === 429) {
        if (stripos((string)$body, 'Quota') !== false) {
            $pdo->prepare("UPDATE be_usage SET exhausted=1 WHERE day=?")->execute([be_today()]);
            throw new RuntimeException('BrickEconomy daily quota reached. Resets at midnight UTC.');
        }
        throw new RuntimeException('BrickEconomy per-minute limit hit; try again in a minute.');
    }
    if ($code === 401 || $code === 403) throw new RuntimeException("BrickEconomy rejected the API key ($code).");
    if ($code === 404) return ['not_found' => true];
    if ($code < 200 || $code >= 300) throw new RuntimeException("BrickEconomy returned HTTP $code.");
    $j = json_decode((string)$body, true);
    if (!is_array($j)) throw new RuntimeException('BrickEconomy returned unreadable data.');
    $d = isset($j['data']) && is_array($j['data']) ? $j['data'] : $j;
    return $d;
}

function be_num(array $d, string $k): ?float { return (isset($d[$k]) && is_numeric($d[$k])) ? (float)$d[$k] : null; }

/** Store a BrickEconomy result and push it into every active unit of the set as a new valuation. */
function be_apply(PDO $pdo, string $setNum, array $d): array {
    $now = now_iso();
    if (!empty($d['not_found'])) {
        $pdo->prepare("INSERT INTO be_cache(set_num,fetched_at,last_error) VALUES(?,?,?) ON CONFLICT(set_num) DO UPDATE SET fetched_at=excluded.fetched_at,last_error=excluded.last_error")
            ->execute([$setNum, $now, 'Not found on BrickEconomy']);
        return ['set_num' => $setNum, 'units_updated' => 0, 'error' => 'Not found on BrickEconomy'];
    }
    $new = be_num($d, 'current_value_new');
    $used = be_num($d, 'current_value_used');
    $low = be_num($d, 'current_value_used_low');
    $high = be_num($d, 'current_value_used_high');
    $retail = be_num($d, 'retail_price_us');
    $growth = be_num($d, 'rolling_growth_12months') ?? be_num($d, 'rolling_growth_lastyear');
    $pdo->prepare("INSERT INTO be_cache(set_num,fetched_at,value_new,value_used,used_low,used_high,retail_us,retired,retired_date,growth_12m,momentum,raw_json,last_error)
                   VALUES(?,?,?,?,?,?,?,?,?,?,?,?,NULL)
                   ON CONFLICT(set_num) DO UPDATE SET fetched_at=excluded.fetched_at,value_new=excluded.value_new,value_used=excluded.value_used,used_low=excluded.used_low,used_high=excluded.used_high,
                   retail_us=excluded.retail_us,retired=excluded.retired,retired_date=excluded.retired_date,growth_12m=excluded.growth_12m,momentum=excluded.momentum,raw_json=excluded.raw_json,last_error=NULL")
        ->execute([$setNum, $now, $new, $used, $low, $high, $retail, isset($d['retired']) ? (int)(bool)$d['retired'] : null,
                   $d['retired_date'] ?? null, $growth, isset($d['market_momentum']) ? (string)(is_scalar($d['market_momentum']) ? $d['market_momentum'] : json_encode($d['market_momentum'])) : null,
                   json_encode($d)]);

    // Used value: BrickEconomy's used value, else the middle of its used range.
    $usedForMarket = $used ?? (($low !== null && $high !== null) ? round(($low + $high) / 2, 2) : null);
    $s = $pdo->prepare("SELECT unit_id FROM inventory_units WHERE catalog_set_num=? AND status IN ('available','listed','reserved')");
    $s->execute([$setNum]);
    $n = 0;
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $unitId) {
        $o = latest_valuation_row($pdo, $unitId) ?? [];
        $label = $o['source_label'] ?? '';
        if (stripos($label, 'BrickEconomy') === false) $label = trim($label . ($label ? ' + ' : '') . 'BrickEconomy');
        $pdo->prepare("INSERT INTO valuations(valuation_id,unit_id,observed_at,currency,source_label,msrp,whole_new,whole_used,part_out_sold,part_out_for_sale,notes) VALUES(?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([uuidv4(), $unitId, $now, 'USD', $label,
                       $o['msrp'] ?? $retail, $new ?? ($o['whole_new'] ?? null), $usedForMarket ?? ($o['whole_used'] ?? null),
                       $o['part_out_sold'] ?? null, $o['part_out_for_sale'] ?? null,
                       'BrickEconomy refresh' . ($low !== null ? " (used range {$low}–{$high})" : '')]);
        save_unit_pricing($pdo, $unitId);
        $n++;
    }
    return ['set_num' => $setNum, 'units_updated' => $n, 'value_new' => $new, 'value_used' => $usedForMarket, 'used_low' => $low, 'used_high' => $high];
}

/** Active sets whose BrickEconomy data is missing or older than the cutoff. */
function be_stale_sets(PDO $pdo, ?string $forceSince = null): array {
    $cutoff = $forceSince ?: (new DateTimeImmutable('now'))->modify('-' . BE_CACHE_TTL_DAYS . ' days')->format(DateTimeInterface::ATOM);
    $s = $pdo->prepare("SELECT DISTINCT u.catalog_set_num FROM inventory_units u LEFT JOIN be_cache c ON c.set_num=u.catalog_set_num
                        WHERE u.catalog_set_num IS NOT NULL AND u.status IN ('available','listed','reserved')
                          AND (c.fetched_at IS NULL OR c.fetched_at < ?) ORDER BY c.fetched_at IS NOT NULL, c.fetched_at, u.catalog_set_num");
    $s->execute([$cutoff]);
    return $s->fetchAll(PDO::FETCH_COLUMN);
}

// ---------- HTTP endpoint (owner only) ----------
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    require_role([ROLE_OWNER]);
    $pdo = db();
    $a = $_GET['action'] ?? '';
    $d = body_json();
    try {
        if ($a === 'status') {
            $key = be_api_key($pdo);
            $active = (int)$pdo->query("SELECT COUNT(DISTINCT catalog_set_num) FROM inventory_units WHERE catalog_set_num IS NOT NULL AND status IN ('available','listed','reserved')")->fetchColumn();
            $recent = $pdo->query("SELECT set_num,fetched_at,value_new,value_used,used_low,used_high,last_error FROM be_cache ORDER BY fetched_at DESC LIMIT 10")->fetchAll();
            json_response(['ok' => true, 'key_set' => (bool)$key, 'key_hint' => $key ? '…' . substr($key, -4) : null,
                'key_from_file' => defined('BRICKECONOMY_API_KEY') && BRICKECONOMY_API_KEY !== '',
                'usage' => be_usage($pdo), 'active_sets' => $active, 'stale_sets' => count(be_stale_sets($pdo)),
                'ttl_days' => BE_CACHE_TTL_DAYS, 'interval_seconds' => BE_MIN_SECONDS_BETWEEN, 'recent' => $recent]);
        }
        if ($a === 'key_save') {
            $k = trim((string)($d['api_key'] ?? ''));
            if ($k === '') $pdo->exec("DELETE FROM app_meta WHERE meta_key='brickeconomy_api_key'");
            else $pdo->prepare("INSERT INTO app_meta(meta_key,meta_value) VALUES('brickeconomy_api_key',?) ON CONFLICT(meta_key) DO UPDATE SET meta_value=excluded.meta_value")->execute([$k]);
            json_response(['ok' => true, 'key_set' => $k !== '']);
        }
        if ($a === 'refresh_next') {
            // force_since: ISO time the "force refresh all" run started; sets fetched after it are skipped.
            $since = isset($d['force_since']) && is_string($d['force_since']) ? $d['force_since'] : null;
            $sets = be_stale_sets($pdo, $since);
            if (!$sets) json_response(['ok' => true, 'processed' => false, 'remaining' => 0, 'usage' => be_usage($pdo)]);
            $set = $sets[0];
            try {
                $r = be_apply($pdo, $set, be_fetch_set($pdo, $set));
            } catch (Throwable $e) {
                $pdo->prepare("INSERT INTO be_cache(set_num,fetched_at,last_error) VALUES(?,?,?) ON CONFLICT(set_num) DO UPDATE SET last_error=excluded.last_error")
                    ->execute([$set, '1970-01-01T00:00:00+00:00', $e->getMessage()]);
                json_response(['ok' => false, 'error' => $e->getMessage(), 'set_num' => $set, 'usage' => be_usage($pdo), 'remaining' => count($sets)], 502);
            }
            json_response(['ok' => true, 'processed' => true, 'result' => $r, 'remaining' => count($sets) - 1, 'usage' => be_usage($pdo)]);
        }
        if ($a === 'refresh_set') {
            $set = clean_set_num($d['set_num'] ?? null);
            if (!$set) json_response(['ok' => false, 'error' => 'Set number required.'], 422);
            json_response(['ok' => true, 'result' => be_apply($pdo, $set, be_fetch_set($pdo, $set)), 'usage' => be_usage($pdo)]);
        }
        json_response(['ok' => false, 'error' => 'Unknown action'], 404);
    } catch (Throwable $e) {
        json_response(['ok' => false, 'error' => $e->getMessage(), 'usage' => be_usage($pdo)], 502);
    }
}
