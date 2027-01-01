<?php
/**
 * EverShelf — standalone (single-phone) install: the features that need a server.
 *
 * The Android standalone app runs this same payload on the phone's own loopback
 * (docs/ANDROID-STANDALONE-APP.md). There is one device, no LAN, no second phone to
 * pair and no machine to notify: `.env` carries `EVERSHELF_STANDALONE=1`, rendered by
 * the shell on first boot (evershelf-standalone/…/PhpRuntime.kt).
 *
 * What stays: the pantry, the shopping list, recipes, medicines, the backup/export of
 * the local database — and **the AI** (provider key, recipe generation, SHELFY chat,
 * receipt OCR, product hints): a phone has an internet connection and the model is the
 * point of the app.
 *
 * What goes: every integration that talks to ANOTHER service — Home Assistant, the
 * notifications (ntfy/webhook/web push/Telegram), the ICS calendar feed, the smart
 * scale gateway, Mealie, the Google Drive backup, the Health Connect bridge, the
 * Bring! mirror, and the integration surface (REST manifest, pairing code, the batch /
 * events endpoints Home Assistant automations call, the web update pill — the shell
 * owns updates and asks GitHub itself, see UpdateChecker.kt).
 *
 * The frontend hides the same features with `html.is-standalone [data-server-only]`
 * (assets/css/style.css, index.html); this file is the half that a stray request or a
 * stale tab cannot bypass.
 */

/** `1`, `true`, `yes`, `on` — the values the shell's `.env` may use for the flag. */
function evershelfStandaloneFlagOn(mixed $raw): bool
{
    return in_array(strtolower(trim((string)$raw)), ['1', 'true', 'yes', 'on'], true);
}

/** Is this install the standalone Android app (no server behind it)? */
function evershelfIsStandalone(): bool
{
    static $on = null;
    if ($on === null) {
        $on = evershelfStandaloneFlagOn(env('EVERSHELF_STANDALONE', ''));
    }
    return $on;
}

/**
 * Actions that answer "there is no server here" on a standalone install.
 *
 * Named one by one (not a prefix rule only) so the list can be read as the contract:
 * what a phone does not have. `ha_*` and `mealie_*` families are matched by prefix in
 * evershelfStandaloneBlocksAction().
 *
 * @return string[]
 */
function evershelfStandaloneBlockedActions(): array
{
    return [
        // Home Assistant (sensors, shopping push, recipe generation, price refresh)
        'ha_sensor', 'ha_info', 'ha_shopping_items', 'ha_test', 'ha_calendar',
        'ha_suggest_recipe', 'ha_generate_recipe', 'ha_refresh_prices', 'ha_clear_expired',
        // Notifications: ntfy / generic webhook / web push / Telegram
        'notify_test', 'notify_healthcheck_test',
        'webpush_subscribe', 'webpush_unsubscribe', 'webpush_inbox', 'webpush_test',
        'notification_action', 'telegram_webhook',
        // Calendar feed (ICS) for an external calendar client
        'calendar_ics', 'get_ics_settings', 'rotate_ics_token',
        // Google Drive backup (the local backup in Settings stays)
        'gdrive_push', 'gdrive_test', 'gdrive_oauth_url', 'gdrive_oauth_exchange',
        'gdrive_oauth_callback',
        // Health Connect bridge: another app pushing to the server. `health_status` and
        // `health_profile_save` stay — the profile feeds the recipe fuel numbers.
        'health_ingest', 'health_bridge_hello', 'health_bridge_summary',
        'health_bridge_token_create', 'health_bridge_qr', 'health_unlink', 'health_meal_log',
        // Bring! mirror of the shopping list (the built-in list is the default)
        'bring_list', 'bring_suggest', 'bring_remove', 'bring_migrate_names',
        // Integration surface: REST manifest (api/v1), device pairing, the endpoints HA
        // automations call, and the web update pill (the shell updates itself)
        'api_manifest', 'pairing_code', 'events_since',
        'inventory_batch_use', 'inventory_batch_add', 'shopping_batch_add',
        'check_update',
    ];
}

/** Should this action be answered with the standalone no-op? */
function evershelfStandaloneBlocksAction(string $action): bool
{
    if ($action === '' || !evershelfIsStandalone()) {
        return false;
    }
    if (str_starts_with($action, 'ha_') || str_starts_with($action, 'mealie_')) {
        return true;
    }
    return in_array($action, evershelfStandaloneBlockedActions(), true);
}

/**
 * The honest no-op for a blocked action: same shape as the demo gate in the router,
 * so a screen that still asks (a stale tab, a cached page) goes quietly blank instead
 * of filling the phone with error toasts. Used by the router and by the early-exit
 * branches that answer before it (health_bridge_hello, gdrive_oauth_callback).
 */
function evershelfStandaloneRefuseAction(string $action): void
{
    if (!evershelfStandaloneBlocksAction($action)) {
        return;
    }
    if (class_exists('EverLog')) {
        EverLog::warn('standalone blocked', ['event' => 'standalone_blocked', 'action' => $action]);
    }
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['success' => true, 'standalone' => true, 'ignored' => true]);
    exit;
}
