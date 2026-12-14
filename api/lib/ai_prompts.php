<?php
/**
 * EverShelf — AI prompt fragments (loaded from the dedicated language JSON files).
 *
 * Prompt copy used to be embedded in PHP and, for the first photo-identification flow, a
 * hardcoded Italian string (issue #260). All prompt text now lives in api/prompts/<lang>.json
 * and this file only resolves the fragments for the active language.
 */

/**
 * Meal / sub-type labels used INSIDE the recipe prompt.
 *
 * These are prose the model reads (examples included), not name matching. The values are
 * data in api/prompts/<lang>.json → recipe_labels.
 */
function evershelfRecipePromptLabels(?string $lang = null): array
{
    $labels = evershelfPromptGet($lang, 'recipe_labels', []);
    return is_array($labels) ? $labels : ['meal_labels' => [], 'meal_labels_simple' => [], 'sub_types' => []];
}

/**
 * Prompt fragments for the photo-identification flow.
 *
 * The category tokens stay canonical (never translated) because mapToLocalCategory() in
 * assets/js/app.js matches them against CATEGORY_ICONS keys; only the sentence around them is
 * localized. Values come from api/prompts/<lang>.json → identify.
 */
function evershelfIdentifyPromptFragments(string $lang): array
{
    $fragments = evershelfPromptGet($lang, 'identify', []);
    return is_array($fragments) ? $fragments : [];
}

/**
 * Prompt fragments for the one-word product classification used as a shopping name / genre.
 *
 * Values come from api/prompts/<lang>.json → classify; the cache key in
 * _geminiClassifyProduct() includes the language so an old translation cannot be replayed.
 */
function evershelfClassifyPromptFragments(string $lang): array
{
    $fragments = evershelfPromptGet($lang, 'classify', []);
    return is_array($fragments) ? $fragments : [];
}
