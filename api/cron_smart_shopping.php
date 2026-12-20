<?php
/**
 * Cron: pre-compute smart shopping list and save to cache.
 * Install with:  crontab -e
 *   *\/5 * * * * php /var/www/html/evershelf/api/cron_smart_shopping.php >> /var/www/html/evershelf/data/cron.log 2>&1
 */

// Only allow CLI execution — block HTTP access
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// Define CRON_MODE before loading bootstrap so the HTTP router is skipped
define('CRON_MODE', true);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/index.php';

const CACHE_FILE = __DIR__ . '/../data/smart_shopping_cache.json';

evershelfRotateCronLog();

// Dead man's switch: mark the run as started (no-op without a ping URL).
evershelfHealthcheckPing('smart_shopping', 'start');

try {
    $db = getDB();

    // Capture the JSON output of smartShopping()
    ob_start();
    smartShopping($db);
    $json = ob_get_clean();

    $decoded = json_decode($json, true);
    if (!$decoded || !isset($decoded['success'])) {
        throw new RuntimeException('Invalid JSON from smartShopping(): ' . substr($json, 0, 200));
    }

    $decoded['cached_at'] = date('c');
    $decoded['cached_ts'] = time();

    if (file_put_contents(CACHE_FILE, json_encode($decoded, JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
        throw new RuntimeException('Cannot write cache file: ' . CACHE_FILE);
    }

    $itemCount = count($decoded['items'] ?? []);
    echo '[' . date('Y-m-d H:i:s') . '] OK — ' . $itemCount . " items cached\n";

    // ── Bring! server-side sync ───────────────────────────────────────────
    // Only when SHOPPING_MODE=bring. Internal list uses internalShoppingAutoAddCritical.
    try {
        if (isShoppingBringMode()) {
        $cleanupResult = bringCleanupObsolete($db);
        if (isset($cleanupResult['skipped'])) {
            echo '[' . date('Y-m-d H:i:s') . '] Bring! cleanup skipped: ' . $cleanupResult['skipped'] . "\n";
        } else {
            echo '[' . date('Y-m-d H:i:s') . '] Bring! cleanup — removed: ' . ($cleanupResult['removed'] ?? 0)
                . '/' . ($cleanupResult['candidates'] ?? 0) . ' candidates'
                . ($cleanupResult['errors'] ? ', errors: ' . $cleanupResult['errors'] : '') . "\n";
        }

        $dedupeResult = bringDedupeGenerics($db);
        if (isset($dedupeResult['skipped'])) {
            echo '[' . date('Y-m-d H:i:s') . '] Bring! dedupe skipped: ' . $dedupeResult['skipped'] . "\n";
        } else {
            echo '[' . date('Y-m-d H:i:s') . '] Bring! dedupe — removed: ' . ($dedupeResult['removed'] ?? 0)
                . ', merged specs: ' . ($dedupeResult['merged'] ?? 0) . "\n";
        }

        $specsResult = bringSyncSpecs($db);
        if (isset($specsResult['skipped'])) {
            echo '[' . date('Y-m-d H:i:s') . '] Bring! specs skipped: ' . $specsResult['skipped'] . "\n";
        } else {
            echo '[' . date('Y-m-d H:i:s') . '] Bring! specs — updated: ' . ($specsResult['updated'] ?? 0) . "\n";
        }

        $addResult = bringAutoAddCritical($db);
        if (isset($addResult['skipped'])) {
            echo '[' . date('Y-m-d H:i:s') . '] Bring! auto-add skipped: ' . $addResult['skipped'] . "\n";
        } else {
            echo '[' . date('Y-m-d H:i:s') . '] Bring! auto-add — added: ' . ($addResult['added'] ?? 0)
                . ', updated specs: ' . ($addResult['updated'] ?? 0) . "\n";
        }

        $dedupeFinal = bringDedupeGenerics($db);
        if (!isset($dedupeFinal['skipped']) && (($dedupeFinal['removed'] ?? 0) > 0)) {
            echo '[' . date('Y-m-d H:i:s') . '] Bring! dedupe (final) — removed: ' . ($dedupeFinal['removed'] ?? 0) . "\n";
        }
        } else {
            $internalCleanup = internalShoppingCleanupObsolete($db);
            if (isset($internalCleanup['skipped'])) {
                echo '[' . date('Y-m-d H:i:s') . '] Internal list cleanup skipped: ' . $internalCleanup['skipped'] . "\n";
            } else {
                echo '[' . date('Y-m-d H:i:s') . '] Internal list cleanup — removed: ' . ($internalCleanup['removed'] ?? 0)
                    . '/' . ($internalCleanup['candidates'] ?? 0) . " candidates\n";
            }
            internalShoppingNormalizeNames($db);
            internalShoppingPruneCovered($db);
            internalShoppingDedupeGenerics($db);

            $internalAdd = internalShoppingAutoAddCritical($db);
            if (isset($internalAdd['skipped'])) {
                echo '[' . date('Y-m-d H:i:s') . '] Internal list auto-add skipped: ' . $internalAdd['skipped'] . "\n";
            } else {
                echo '[' . date('Y-m-d H:i:s') . '] Internal list auto-add — added: ' . ($internalAdd['added'] ?? 0)
                    . ', updated: ' . ($internalAdd['updated'] ?? 0)
                    . ', deduped: ' . ($internalAdd['deduped'] ?? 0) . "\n";
            }
        }
    } catch (Throwable $be) {
        echo '[' . date('Y-m-d H:i:s') . '] Bring! sync warning: ' . $be->getMessage() . "\n";
    }

    // ── Shelf life pre-warming ────────────────────────────────────────────
    // Pre-warm the opened shelf life cache for opened items not yet cached.
    // Capped at 5 items per cron cycle to avoid Gemini rate limits.
    try {
        $prewarmResult = prewarmShelfLifeCache($db, 1);
        if ($prewarmResult['warmed'] > 0) {
            echo '[' . date('Y-m-d H:i:s') . '] Shelf life pre-warm — warmed: ' . $prewarmResult['warmed']
                . ', skipped: ' . $prewarmResult['skipped'] . "\n";
        }
    } catch (Throwable $pe) {
        echo '[' . date('Y-m-d H:i:s') . '] Shelf life pre-warm warning: ' . $pe->getMessage() . "\n";
    }

    // ── Offline barcode catalog (weekly by default) ─────────────────────
    if (env('BARCODE_OFFLINE_ENABLED', 'true') === 'true') {
        try {
            $syncDays = max(1, min(90, (int)env('BARCODE_OFFLINE_SYNC_DAYS', '7')));
            $lastSync = $db->query("SELECT value FROM app_settings WHERE key = 'barcode_catalog_last_sync'")->fetchColumn();
            $ageDays = $lastSync ? (time() - strtotime((string)$lastSync)) / 86400 : 999;
            if ($ageDays >= $syncDays) {
                $bcResult = barcodeCatalogSync($db, 50);
                echo '[' . date('Y-m-d H:i:s') . '] Barcode catalog sync — refreshed: '
                    . ($bcResult['refreshed'] ?? 0) . '/' . ($bcResult['total'] ?? 0)
                    . ', failed: ' . ($bcResult['failed'] ?? 0) . "\n";
            }
        } catch (Throwable $be) {
            echo '[' . date('Y-m-d H:i:s') . '] Barcode catalog sync warning: ' . $be->getMessage() . "\n";
        }
    }

    // ── DB cleanup (retention policy) ────────────────────────────────────
    // Delete old recipes and transactions based on .env retention settings.
    try {
        ob_start();
        dbCleanup($db);
        ob_end_clean();
        echo '[' . date('Y-m-d H:i:s') . '] DB cleanup done'
            . ' (recipes >' . env('RECIPE_RETENTION_DAYS','7') . 'd'
            . ', tx >' . env('TRANSACTION_RETENTION_DAYS','90') . 'd' . ")\n";
    } catch (Throwable $ce) {
        echo '[' . date('Y-m-d H:i:s') . '] DB cleanup warning: ' . $ce->getMessage() . "\n";
    }

    // ── Daily incremental backup ──────────────────────────────────────────
    // Create a local backup at most once every 23 h; also push to Google Drive
    // if GDRIVE_ENABLED=true.  The guard prevents multiple backups per day even
    // though the cron runs every 5 minutes.
    if (env('BACKUP_ENABLED', 'true') === 'true') {
        try {
            $lastBackupTs = 0;
            if (file_exists(BACKUP_LAST_TS_PATH)) {
                $lastData     = json_decode(file_get_contents(BACKUP_LAST_TS_PATH), true) ?: [];
                $lastBackupTs = (int)($lastData['ts'] ?? 0);
            }
            if (time() - $lastBackupTs >= 82800) { // 23 h
                $backupResult = createLocalBackup($db);
                if ($backupResult['success']) {
                    echo '[' . date('Y-m-d H:i:s') . '] Backup local: ' . $backupResult['filename']
                        . ' (' . $backupResult['size_kb'] . 'KB, purged ' . $backupResult['purged'] . " old)\n";
                    if (env('GDRIVE_ENABLED', 'false') === 'true') {
                        $gResult = backupToGDrive($db);
                        if ($gResult['success']) {
                            echo '[' . date('Y-m-d H:i:s') . '] Backup GDrive: OK'
                                . ' (purged remote: ' . ($gResult['purged_remote'] ?? 0) . ")\n";
                        } else {
                            echo '[' . date('Y-m-d H:i:s') . '] Backup GDrive warning: ' . ($gResult['error'] ?? 'unknown') . "\n";
                        }
                    }
                } else {
                    echo '[' . date('Y-m-d H:i:s') . '] Backup warning: ' . ($backupResult['error'] ?? 'unknown') . "\n";
                }
            }
        } catch (Throwable $be) {
            echo '[' . date('Y-m-d H:i:s') . '] Backup error: ' . $be->getMessage() . "\n";
        }
    }

} catch (Throwable $e) {
    $msg = $e->getMessage();
    echo '[' . date('Y-m-d H:i:s') . '] ERROR: ' . $msg . "\n";
    // Report to GitHub Issues (uses the same _phpErrorReport from index.php)
    _phpErrorReport($msg, $e->getFile(), $e->getLine(), $e->getTraceAsString(), get_class($e));
    // Tell the watchdog now instead of waiting for the next missing ping.
    evershelfHealthcheckPing('smart_shopping', 'fail', $msg);
    exit(1);
}

// ── Expiry alerts: Home Assistant webhook + NOTIFY_* channels ─────────────────
// ONE daily expiry check feeds both rivers: `_fireHaWebhook()` fans the event out to
// the ntfy/webhook channels (api/lib/notify.php) and only then applies its own HA gate.
// The check itself used to live behind `HA_ENABLED` + `HA_WEBHOOK_ID`, so an install
// with ntfy configured (NOTIFY_ENABLED=true, NOTIFY_EVENTS=expiry_alert) and Home
// Assistant off never received an expiry alert at all (issue #321).
// It now runs when EITHER channel is configured; the HA gate stays in the sender.
// A Home Assistant install that only pushes through HA_NOTIFY_SERVICE (no webhook id)
// counts as configured too: `evershelfNotifySend()` delivers to it.
$haExpiryReady = env('HA_ENABLED', 'false') === 'true'
    && (env('HA_WEBHOOK_ID', '') !== '' || env('HA_NOTIFY_SERVICE', '') !== '');
$notifyExpiryReady = function_exists('evershelfNotifyEnabled')
    && evershelfNotifyEnabled()
    && function_exists('evershelfNotifyEventEnabled')
    && evershelfNotifyEventEnabled('expiry_alert')
    && count(evershelfNotifyChannels()) > 0;
// Browser Web Push is its own switch (Settings → «Notifiche push»): the cron has no page, so
// a subscribed install must be able to receive the digest without NOTIFY_ENABLED as well.
$webPushExpiryReady = function_exists('evershelfWebPushEnabled')
    && evershelfWebPushEnabled()
    && function_exists('evershelfWebPushVapidMaterial')
    && evershelfWebPushVapidMaterial() !== null
    && function_exists('evershelfWebPushHasSubscriptions')
    && evershelfWebPushHasSubscriptions($db);
if ($haExpiryReady || $notifyExpiryReady || $webPushExpiryReady) {
    try {
        // The check runs on the first cron pass of the day (once-per-day flag file).
        // The image's PHP runs on UTC, so a US household got its alert in the evening:
        // EXPIRY_ALERT_HOUR (0-23, server local time) moves the pass, and an empty
        // value keeps the old "as soon as the day turns" behaviour.
        $expiryHourRaw = trim((string)env('EXPIRY_ALERT_HOUR', ''));
        $expiryHour = null;
        if ($expiryHourRaw !== '' && ctype_digit($expiryHourRaw)) {
            $expiryHour = max(0, min(23, (int)$expiryHourRaw));
        }
        $expiryHourReached = $expiryHour === null || (int)date('G') >= $expiryHour;
        // The file keeps its historical `ha_` name on purpose: an install that already
        // fired today must not receive the same alert twice after this update.
        $haFlagFile = __DIR__ . '/../data/ha_expiry_notified_' . date('Y-m-d') . '.json';
        if ($expiryHourReached && !file_exists($haFlagFile)) {
            $expiryDays = max(1, (int)env('HA_EXPIRY_DAYS', '3'));
            $expiringItems = $db->query(
                "SELECT p.id AS product_id, i.id AS inventory_id,
                        p.name, p.brand, p.category, p.unit, p.default_quantity, p.package_unit,
                        i.quantity, i.location, i.expiry_date, i.opened_at, i.vacuum_sealed
                 FROM inventory i JOIN products p ON i.product_id = p.id
                 WHERE i.quantity > 0 AND i.expiry_date IS NOT NULL
                   AND i.expiry_date BETWEEN date('now') AND date('now', '+{$expiryDays} days')
                 ORDER BY i.expiry_date ASC LIMIT 20"
            )->fetchAll(PDO::FETCH_ASSOC);

            $expiredItems = $db->query(
                "SELECT p.id AS product_id, i.id AS inventory_id,
                        p.name, p.brand, p.category, p.unit, p.default_quantity, p.package_unit,
                        i.quantity, i.location, i.expiry_date, i.opened_at, i.vacuum_sealed
                 FROM inventory i JOIN products p ON i.product_id = p.id
                 WHERE i.quantity > 0 AND i.expiry_date IS NOT NULL
                   AND i.expiry_date < date('now')
                 ORDER BY i.expiry_date ASC LIMIT 10"
            )->fetchAll(PDO::FETCH_ASSOC);

            // Normalise rows to full product format
            if (!function_exists('_haFormatProduct')) {
                function _haFormatProduct(array $row): array {
                    $daysRemaining = null;
                    if (!empty($row['expiry_date'])) {
                        $diff = (new DateTime(date('Y-m-d')))->diff(new DateTime($row['expiry_date']));
                        $daysRemaining = (int)$diff->format('%r%a');
                    }
                    return [
                        'product_id'       => (int)($row['product_id'] ?? 0),
                        'inventory_id'     => (int)($row['inventory_id'] ?? 0),
                        'name'             => $row['name'],
                        'brand'            => $row['brand'] ?? null,
                        'category'         => $row['category'] ?? null,
                        'quantity'         => (float)($row['quantity'] ?? 0),
                        'unit'             => $row['unit'] ?? '',
                        'default_quantity' => (float)($row['default_quantity'] ?? 0),
                        'package_unit'     => $row['package_unit'] ?? null,
                        'location'         => $row['location'] ?? null,
                        'expiry_date'      => $row['expiry_date'] ?? null,
                        'days_remaining'   => $daysRemaining,
                        'opened_at'        => $row['opened_at'] ?? null,
                        'vacuum_sealed'    => !empty($row['vacuum_sealed']),
                    ];
                }
            }
            $expiringItems = array_map('_haFormatProduct', $expiringItems);
            $expiredItems  = array_map('_haFormatProduct', $expiredItems);

            // Same attention rules as the EverShelf dashboard: crumbs and the vacuum extension
            // are respected, but a row past its date is IN the digest — the safety verdict is
            // the pill the app shows («Va bene»), never a reason to keep quiet.
            $expiringItems = array_values(array_filter(
                $expiringItems,
                static fn(array $r): bool => evershelfExpiryNeedsAttention($r, $expiryDays)
            ));
            $expiredItems = array_values(array_filter(
                $expiredItems,
                static fn(array $r): bool => evershelfExpiryNeedsAttention($r, $expiryDays)
            ));

            if (!empty($expiringItems)) {
                $names = implode(', ', array_column($expiringItems, 'name'));
                _fireHaWebhook('expiry_alert', [
                    'count'    => count($expiringItems),
                    'items'    => $expiringItems,
                    'type'     => 'expiring_soon',
                    'days'     => $expiryDays,
                    'summary'  => $names,
                ]);
                // The push itself (HA notify service + NOTIFY_* channels) is fired
                // inside _fireHaWebhook() via api/lib/notify.php.
                echo '[' . date('Y-m-d H:i:s') . '] expiry alert fired: ' . count($expiringItems) . " items\n";
            }

            if (!empty($expiredItems)) {
                $expNames = implode(', ', array_column($expiredItems, 'name'));
                _fireHaWebhook('expiry_alert', [
                    'count'   => count($expiredItems),
                    'items'   => $expiredItems,
                    'type'    => 'expired',
                    'summary' => $expNames,
                ]);
                echo '[' . date('Y-m-d H:i:s') . '] expired alert fired: ' . count($expiredItems) . " items\n";
            }

            // Mark as done for today
            file_put_contents($haFlagFile, json_encode(['ts' => time(), 'expiring' => count($expiringItems ?? []), 'expired' => count($expiredItems ?? [])]), LOCK_EX);
            // Clean up old flag files (keep last 7 days)
            foreach (glob(__DIR__ . '/../data/ha_expiry_notified_*.json') as $oldFlag) {
                $flagDate = str_replace([__DIR__ . '/../data/ha_expiry_notified_', '.json'], '', $oldFlag);
                if ($flagDate < date('Y-m-d', strtotime('-7 days'))) @unlink($oldFlag);
            }
        }
    } catch (Throwable $haE) {
        echo '[' . date('Y-m-d H:i:s') . '] expiry alert warning: ' . $haE->getMessage() . "\n";
    }
}

// ── Medicine catalogue: keep it fresh on its own ──────────────────────────────
// The free national formulary (Italy: the AIFA pack export) is a FILE that changes: refreshed
// monthly here, so a household that never opens the settings still scans against today's boxes.
// Only when the module is ON and the data is older than 30 days; a failure keeps what is there.
if (medicalEnabled($db)) {
    try {
        $info = medicinesDatasetInfo($db);
        $updated = (string)($info['updated_at'] ?? '');
        $ageDays = $updated !== '' ? (int)floor((time() - (int)strtotime($updated)) / 86400) : PHP_INT_MAX;
        if (!$info['loaded'] || $ageDays > 30) {
            $cc = medicalActiveCountry($db);
            $module = medicalCountryModule($cc);
            $columnsFn = (string)($module['dataset_columns'] ?? '');
            $sync = (array)($module['dataset_sync'] ?? []);
            if ($sync && $columnsFn !== '' && is_callable($columnsFn)) {
                @set_time_limit(0);
                $result = medicinesSyncSources($db, $sync, (array)$columnsFn(), ['truncate' => false]);
                EverLog::info('Medicine catalogue synced by cron', [
                    'event' => 'med_catalog_sync_cron',
                    'country' => $cc,
                    'saved' => (int)($result['saved'] ?? 0),
                    'error' => (string)($result['error'] ?? ''),
                    'age_days' => $ageDays === PHP_INT_MAX ? -1 : $ageDays,
                ]);
                echo '[' . date('Y-m-d H:i:s') . '] Medicine catalogue: ' . (int)($result['saved'] ?? 0) . " rows
";
            }
        }
    } catch (Throwable $medE) {
        EverLog::warn('Medicine catalogue sync failed in cron', [
            'event' => 'med_catalog_sync_cron_failed',
            'message' => $medE->getMessage(),
        ]);
    }
}

// ── Avahi/mDNS discovery registration ─────────────────────────────────────────
// If avahi-daemon is running on this host, register the _evershelf._tcp service
// so that Home Assistant can auto-discover this instance via Zeroconf.
if (function_exists('shell_exec')) {
    try {
        $avahiService = '/etc/avahi/services/evershelf.xml';
        // Only create/update if avahi-daemon is installed and the file doesn't exist yet
        if (!file_exists($avahiService) && (shell_exec('which avahi-daemon 2>/dev/null') || shell_exec('which avahi-publish 2>/dev/null'))) {
            $template = __DIR__ . '/../docker/avahi-evershelf.xml';
            if (file_exists($template)) {
                $xml = file_get_contents($template);
                @file_put_contents($avahiService, $xml, LOCK_EX);
                echo '[' . date('Y-m-d H:i:s') . '] Avahi mDNS service registered at ' . $avahiService . "\n";
            }
        }
    } catch (Throwable $avahiE) {
        // Non-fatal: avahi not available
    }
}

// ── Mealie: a cooked recipe is pushed automatically ──────────────────────────
// Every cooked archive recipe that is not in Mealie yet is pushed here, a few per run:
// a bounded number of HTTP calls, never on a page load. Silent without Mealie.
try {
    if (function_exists('mealiePushPendingCooked')) {
        $mealiePush = mealiePushPendingCooked($db, 3);
        if (!empty($mealiePush['count'])) {
            echo '[' . date('Y-m-d H:i:s') . '] Mealie: ' . (int)$mealiePush['count'] . " ricette inviate
";
        }
    }
} catch (Throwable $mealiePushE) {
    // Non-fatal: Mealie unreachable is not a reason to fail the cron.
    EverLog::warn('Mealie push skipped', ['event' => 'mealie_push_cron_failed', 'error' => $mealiePushE->getMessage()]);
}

// ── Mealie: keep the recipe catalogue index fresh ──────────────────────────────
// The catalogue (browse / recipe sheet / weekly planner) reads `data/mealie_index.db`, and
// only the «Sincronizza» button used to fill it: the index sat at 64 recipes while Mealie
// held 89 («mancano le ricette»). The incremental sync costs ONE paginated list when nothing
// changed and fetches details only for the new/changed slugs. At most once an hour, never
// blocking a page load, silent without Mealie.
try {
    if (function_exists('mealieConfigured') && mealieConfigured() && function_exists('mealieIndexSyncIncremental')) {
        $idx = mealieIndexDb();
        $lastIndexSync = (int)mealieIndexMetaGet($idx, 'last_synced_at', '0');
        if ($lastIndexSync === 0 || (time() - $lastIndexSync) >= 3600) {
            $mealieIndexSync = mealieIndexSyncIncremental(false);
            $changed = (int)($mealieIndexSync['added'] ?? 0) + (int)($mealieIndexSync['updated'] ?? 0) + (int)($mealieIndexSync['deleted'] ?? 0);
            if (!empty($mealieIndexSync['success']) && $changed > 0) {
                echo '[' . date('Y-m-d H:i:s') . '] Mealie: catalogue index synced (+' . (int)($mealieIndexSync['added'] ?? 0) . ' / ~' . (int)($mealieIndexSync['updated'] ?? 0) . ")\n";
            }
        }
    }
} catch (Throwable $mealieIdxE) {
    EverLog::warn('Mealie index sync skipped', ['event' => 'mealie_index_cron_failed', 'error' => $mealieIdxE->getMessage()]);
}

// ── Cron watchdog: success ping ───────────────────────────────────────────────
// The last line of the script, so it is reached only when the whole run survived.
// If it stops arriving, Healthchecks.io / Uptime Kuma alerts after the grace
// period — that is what makes a dead cron visible. No-op without a ping URL.
evershelfHealthcheckPing('smart_shopping', 'ok', 'completed');
