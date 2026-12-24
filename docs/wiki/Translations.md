# 🌍 Translations

EverShelf uses JSON translation files in the `translations/` folder. The app auto-detects the browser language on load and falls back to English.

---

## Currently Supported Languages

| Language | File | Status |
|----------|------|--------|
| 🇮🇹 Italian | `translations/it.json` | ✅ Complete (base language, 2184 keys) |
| 🇬🇧 English | `translations/en.json` | ✅ Complete — the fallback for every other locale |
| 🇩🇪 German | `translations/de.json` | ✅ Complete |
| 🇫🇷 French | `translations/fr.json` | ✅ Complete |
| 🇪🇸 Spanish | `translations/es.json` | ✅ Complete |
| 🇨🇳 Chinese (simplified) | `translations/zh.json` | ✅ Complete |
| 🇧🇷 Portuguese (Brazil) | `translations/pt.json` | ✅ Complete |

`python3 scripts/i18n-audit.py` reports the current count and exits `1` the moment a
locale falls behind; `python3 scripts/i18n-value-audit.py` lists the keys whose value is
still English.

---

## Adding a New Language

### 1. Copy the base file

```bash
cp translations/it.json translations/pt.json
```

### 2. Translate all values

Open `pt.json` in your editor and translate every **value** (leave the **keys** unchanged).

```json
{
  "app": {
    "name": "EverShelf",
    "loading": "Chargement..."   ← translate this
  },
  "nav": {
    "title": "🏠 EverShelf",    ← keep emoji, translate text
    "home": "Accueil"
  }
}
```

**Rules:**
- Never change the key names (left side of `:`)
- Keep `{placeholder}` tokens unchanged — they are replaced at runtime
  - Example: `"toast.added": "Added {name} to {location}"` — keep `{name}` and `{location}`
- Keep HTML tags if present (rare): `<strong>`, `<br>`
- Keep emojis (they are part of the UX design) — and **never** print an extra icon next
  to a translated label in code: the value already carries it. Use `iconLabel(icon, key)`
  in JS / `data-i18n` in HTML; `node scripts/check-double-emoji.mjs` fails on a doubled
  icon in any of the shipped locales.
- Plurals: some keys have `_one` / `_many` variants — translate both

### 3. Register the language in the app

The language list is **data**: `assets/js/app.js` reads it from
`_SUPPORTED_LANGS = vocabLanguages()`, which is generated from `api/vocab/<lang>.json`.
So a new locale needs its vocabulary file (`api/vocab/<lang>.json`, with its own `locale`
block: code, name, speech tag, collation) and the regenerated browser copy:

```bash
cp api/vocab/en.json api/vocab/pt.json    # then translate it
php scripts/gen-vocab-js.php              # rewrites assets/js/vocab.generated.js
```

That one file drives the detection allow-list, the language `<select>` in
*Settings → 🌐 Language* (`_populateLanguageSelector()`) and the speech recogniser tag.
The server keeps its own allow-lists, one line per locale, in `api/lib/env.php`
(`evershelfLangCode()`) and `productKindNormalizeLang()` (`api/lib/product_kind.php`) —
`evershelfLangName()` in the same file is the single table of language names the AI
prompts ask for.

A locale is complete when it also ships `api/prompts/<lang>.json` (server prompts and
labels), `api/vocab/<lang>.json` (product words), `data/seasonal_produce_<lang>.json`
(seasonal produce) and the `api/lib/demo_seed.json` / `data/food_facts_fallback.json`
entries — `python3 scripts/i18n-audit.py` and `php scripts/gen-settings-schema.php --check`
tell you what is still missing.

### 4. Check the coverage

```bash
python3 scripts/i18n-audit.py          # keys used in code but missing in a locale → exit 1
python3 scripts/i18n-value-audit.py    # keys whose value is still English (report)
```

### 5. Test

Pick the new language in *Settings → 🌐 Language* (the page reloads), or set the stored
key by hand:

```js
localStorage.setItem('evershelf_lang', 'pt'); location.reload();
```

Missing keys show the raw key name in the UI (e.g. `nav.title`), and `t()` falls back to
English rather than to Italian for any non-Italian locale.

### 6. Submit a PR

Open a pull request with your new locale files (see step 3 for the list) and the
regenerated `assets/js/*.generated.js`. [PR #374](https://github.com/dadaloop82/EverShelf/pull/374)
(Brazilian Portuguese) is the worked example. See [Contributing](Contributing).

---

## Translation Key Structure

The file is a nested JSON object. Here are the main sections:

| Section | Description |
|---------|-------------|
| `app` | General app strings |
| `nav` | Navigation labels |
| `btn` | Button labels |
| `locations` | Storage location names |
| `categories` | Product category names |
| `dashboard` | Dashboard section titles |
| `inventory` | Inventory page strings |
| `use` | Use/consume form strings |
| `add` | Add product form strings |
| `scan` | Barcode scanner strings |
| `recipes` | Recipe page strings |
| `cooking` | Cooking mode strings |
| `shopping` | Shopping list strings |
| `log` | Transaction log strings |
| `settings` | Settings page strings |
| `scale` | Scale integration strings |
| `toast` | Toast notification messages |
| `error` | Error messages |
| `confirm` | Confirmation dialog strings |

---

## Updating Existing Translations

If a new feature adds keys to `it.json` (the base), the same keys must be added to the
other six files (`en`, `de`, `fr`, `es`, `zh`, `pt`).

Locally:

```bash
python3 scripts/i18n-audit.py        # keys used in code but missing in a locale (exit 1)
python3 scripts/i18n-value-audit.py  # keys whose value is still English
```

In CI, the *Validate Translation Files* job checks that every file is valid JSON and that
no locale is missing a **top-level** section present in `it.json`. The full nested audit
(`i18n-audit.py`) runs locally until it is wired into CI, so run it before pushing.

---

## Language Detection Order

1. `?lang=` in the URL (`/?lang=de`, `?lang=zh-CN`, `?lang=fr_FR`) — the deep link the
   marketing/landing pages use. It wins over the stored preference for that boot, and
   is written to `localStorage` so a reload keeps it (`_urlLangOverride()`); changing
   the language from the picker rewrites the parameter instead of undoing it
2. `localStorage.getItem('evershelf_lang')` — the language the user last picked
   (written by `changeLanguage()`; the setup wizard sets it on first run)
3. `navigator.language` / `navigator.languages` (browser preference, first two letters)
4. Fallback: `en` — also when the detected code is not in `_SUPPORTED_LANGS`

Users can change the language in **Settings → 🌐 Language** (the page reloads).
