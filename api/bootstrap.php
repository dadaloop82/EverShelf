<?php
/**
 * EverShelf API bootstrap — shared by HTTP router and cron.
 */
require_once __DIR__ . '/lib/env.php';
loadEnv(); // read .env first: bridges it into getenv()/$_ENV before anything reads config

// Never emit HTML notices before JSON API responses (breaks fetch().json() in the PWA).
if (!defined('CRON_MODE') && env('DISPLAY_ERRORS') !== '1') {
    ini_set('display_errors', '0');
    ini_set('html_errors', '0');
}
require_once __DIR__ . '/lib/constants.php';
require_once __DIR__ . '/lib/github.php';
require_once __DIR__ . '/lib/security.php';
// The standalone (single-phone) install: which integrations need a server and are
// answered with a no-op on the Android app. Read by the router, right after the demo gate.
require_once __DIR__ . '/lib/standalone.php';
require_once __DIR__ . '/lib/mealie.php';
require_once __DIR__ . '/lib/mealie_setup.php';
require_once __DIR__ . '/lib/cron_log.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/lib/shopping_guards.php';
require_once __DIR__ . '/lib/sale_units.php';
// The vocabulary layer: product names/genres/brands/plurals are DATA (api/vocab/<lang>.json),
// this lib only matches them. Loaded before product_kind.php, which reads its dictionaries.
require_once __DIR__ . '/lib/vocabulary.php';
// Language packs: prompts, labels, tips and facts live in api/prompts/<lang>.json.
require_once __DIR__ . '/lib/prompt_pack.php';
// Product rules: the genre (genere) that leads every article title, and the
// automatic promotion of the products the household uses most.
require_once __DIR__ . '/lib/product_kind.php';
require_once __DIR__ . '/lib/auto_favorite.php';
require_once __DIR__ . '/lib/shopping_sync.php';
require_once __DIR__ . '/lib/pairing.php';
require_once __DIR__ . '/lib/health.php';
require_once __DIR__ . '/lib/household.php';
require_once __DIR__ . '/lib/meal_planner.php';
require_once __DIR__ . '/lib/weather.php';
require_once __DIR__ . '/lib/ai_provider.php';
require_once __DIR__ . '/lib/ai_prompts.php';
// SHELFY tools: the chat reads the house through tool calls instead of printing the whole
// pantry into a prompt a small on-device model truncates away.
require_once __DIR__ . '/lib/chat_tools.php';
require_once __DIR__ . '/lib/seasonal.php';
require_once __DIR__ . '/lib/opened_shelf_life.php';
// The household's own PAO (period after opening): the two numbers the notice strip prints can
// be edited, and the value used is the AVERAGE of the corrections for that family in that place.
require_once __DIR__ . '/lib/pao_overrides.php';
require_once __DIR__ . '/lib/medical.php';
// The medicine catalogue (AIFA open data → local SQLite table, imported by
// scripts/import-medicines.php --country=IT). Identification only: no dose, no advice.
require_once __DIR__ . '/lib/medicines.php';
require_once __DIR__ . '/lib/i18n.php';
require_once __DIR__ . '/lib/calendar_ics.php';
require_once __DIR__ . '/lib/recipe_shopping.php';
require_once __DIR__ . '/lib/notify.php';
require_once __DIR__ . '/lib/telegram.php';
require_once __DIR__ . '/lib/healthcheck.php';
require_once __DIR__ . '/lib/open_prices.php';
require_once __DIR__ . '/lib/webpush.php';
// Actionable push (#122): the signed token a notification carries. It reads the
// base64url helpers of webpush.php, so it is loaded right after it.
require_once __DIR__ . '/lib/push_actions.php';
// Support layer: the optional donation/banner question (see api/lib/support.php).
require_once __DIR__ . '/lib/support.php';
// The printable monthly report (#103): reads monthlyStatsData(), the inventory rows and
// the spend ledger, and renders a print-first HTML page (no PDF dependency).
require_once __DIR__ . '/lib/monthly_report.php';
// Freezer lifecycle (#286): the per-category freezer shelf life (data/frozen_shelf_life.json).
require_once __DIR__ . '/lib/frozen_shelf_life.php';

// ── HTTP-only hardening ───────────────────────────────────────────────────────
// Neither of these means anything to a cron job or a script: they judge a REQUEST.
if (!defined('CRON_MODE') && PHP_SAPI !== 'cli') {
    // 1. The DNS-rebinding guard: a Host we do not answer to is refused (opt-in — the names
    //    an installation uses are not knowable from the code, see ALLOWED_HOSTS).
    evershelfEnforceAllowedHosts();
    // 2. An install with no API_TOKEN used to answer the whole LAN, unauthenticated. Mint one
    //    on the first request and enforce it from here on (ALLOW_OPEN_LAN=true opts out), so
    //    the household that never read SECURITY.md is not the one running an open pantry.
    evershelfEnsureApiToken();
}
