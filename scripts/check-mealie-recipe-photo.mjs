// node scripts/check-mealie-recipe-photo.mjs — no browser or network needed.
//
// Reported: a Mealie recipe had no photo and there was no way to give it one from the app
// (a tray covered in the fridge's leftovers could be photographed, the recipe kept the
// grey placeholder). The sheet now takes/picks a photo and Mealie OWNS it:
//   detail.js → POST ?action=mealie_recipe_image (multipart, slug + image)
//   api/index.php → mealieUpdateRecipeImage() → PUT {mealie}/api/recipes/{slug}/image
//   (multipart `image` + `extension`), then the indexed row is refreshed with the new token.
// This locks the whole path plus the five strings in all six locales.
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const locales = ['it', 'en', 'de', 'fr', 'es', 'zh', 'pt'];
const detail = readFileSync(new URL('../assets/js/recipes/detail.js', import.meta.url), 'utf8');
const mealie = readFileSync(new URL('../api/lib/mealie.php', import.meta.url), 'utf8');
const api = readFileSync(new URL('../api/index.php', import.meta.url), 'utf8');
const manifest = readFileSync(new URL('../api/lib/api_manifest.php', import.meta.url), 'utf8');
const translations = {};
for (const lang of locales) {
    translations[lang] = JSON.parse(readFileSync(new URL(`../translations/${lang}.json`, import.meta.url), 'utf8'));
}

// ── The server forwards the file to Mealie as a multipart PUT ─────────────────
assert.match(mealie, /function mealieUpdateRecipeImage\(string \$slug, string \$tmpPath, string \$extension\): array/,
    'api/lib/mealie.php: mealieUpdateRecipeImage(slug, tmpPath, extension)');
assert.match(mealie, /\/api\/recipes\/' \. rawurlencode\(\$slug\) \. '\/image'/,
    'the upload targets Mealie\'s /api/recipes/{slug}/image');
assert.match(mealie, /CURLOPT_CUSTOMREQUEST\s+=>\s+'PUT'/, 'Mealie\'s image endpoint is a PUT');
assert.match(mealie, /'image'\s+=>\s+new CURLFile\(/, 'the multipart carries the file in `image`');
assert.match(mealie, /'extension'\s+=>\s+\$ext/, 'the multipart carries `extension` (Mealie needs it)');

// ── The router action validates and refreshes the index ───────────────────────
assert.match(api, /case 'mealie_recipe_image':/, 'api/index.php: the mealie_recipe_image action');
assert.match(api, /mealieUpdateRecipeImage\(\$slug, \(string\)\$file\['tmp_name'\], \$ext\)/,
    'the action hands the uploaded tmp file to mealieUpdateRecipeImage()');
assert.match(api, /'error_key' => 'recipes\.rc_photo_too_big'/, 'a photo over the cap answers rc_photo_too_big');
assert.match(api, /mealie_recipe_image_failed/, 'a failed upload is logged');
assert.match(api, /mealieIndexUpsertRecipe\(\$idx, \$norm, \$fresh\['data'\]\)/,
    'the indexed row is refreshed with the new image token');
assert.match(manifest, /'mealie_recipe_image' => \[/, 'api_manifest.php documents the action');

// ── The sheet takes/picks a photo and uploads it ──────────────────────────────
assert.match(detail, /async function uploadRecipeImage\(file\)/, 'detail.js: uploadRecipeImage()');
assert.match(detail, /form\.append\('image', file\)/, 'the form field is `image`');
assert.match(detail, /action=mealie_recipe_image&slug=\$\{encodeURIComponent\(state\.recipe\.slug\)\}/,
    'the fetch targets the action with the recipe slug');
assert.match(detail, /'X-EverShelf-Request': '1'/, 'the CSRF guard header is sent');
assert.match(detail, /root\.apiAuthHeaders\(\)/, 'the API token travels with the upload');
assert.ok(detail.includes('\"rc-detail-photo-input\" accept=\"image/*\"'), 'the hidden file input accepts images');
assert.equal(detail.includes('\"rc-detail-photo-input\" capture='), false, 'no capture attribute: the OS chooser offers both camera and gallery');
assert.match(detail, /root\._rcDetailPickImage = /, 'the button opens the chooser');
assert.match(detail, /photoInp\.value = ''/, 'the input resets so the same photo can be picked again');
const photoKeys = [...detail.matchAll(/root\.t\('(recipes\.rc_photo_[a-z_]+)'\)/g)].map((m) => m[1]);
for (const key of ['recipes.rc_photo_btn', 'recipes.rc_photo_uploading', 'recipes.rc_photo_saved']) {
    assert.ok(photoKeys.includes(key), `detail.js uses ${key} literally (the i18n audit can see it)`);
}

// ── Every string exists in the six locales ────────────────────────────────────
const lookup = (obj, key) => key.split('.').reduce(
    (cur, part) => (cur && typeof cur === 'object' && part in cur ? cur[part] : undefined),
    obj
);
for (const key of ['recipes.rc_photo_btn', 'recipes.rc_photo_uploading', 'recipes.rc_photo_saved',
    'recipes.rc_photo_failed', 'recipes.rc_photo_too_big']) {
    for (const lang of locales) {
        const value = lookup(translations[lang], key);
        assert.ok(typeof value === 'string' && value.length > 0, `${lang}: missing translation for ${key}`);
    }
}

console.log('Mealie recipe photo: all checks hold');
