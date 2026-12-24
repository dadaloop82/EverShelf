// node scripts/check-double-emoji.mjs — no browser or network needed.
//
// Reported: «tutte le emoji sono doppie … anche in giro per tutto il programma». The pattern is
// a literal emoji in the template RIGHT BEFORE a t('key') whose translation already starts with
// one: `🗑️ ${t('medical.discard')}` with `medical.discard = "🗑️ Elimina"` printed «🗑️ 🗑️ Elimina».
// One emoji per label: it lives in the translation (or in the template), never both.
import { readFileSync, readdirSync } from 'node:fs';

const locales = ['it', 'en', 'de', 'fr', 'es', 'zh', 'pt'];
const it = JSON.parse(readFileSync(new URL('../translations/it.json', import.meta.url), 'utf8'));
const flatten = (obj, prefix = '') => Object.entries(obj).reduce((out, [k, v]) => {
    const key = prefix ? `${prefix}.${k}` : k;
    return Object.assign(out, v && typeof v === 'object' ? flatten(v, key) : { [key]: v });
}, {});
const flat = flatten(it);
// Emoji / pictographs / arrows / dingbats / enclosed marks — the same range a label can start with.
const EMOJI = /[\u2190-\u21FF\u2300-\u23FF\u25A0-\u27BF\u2B00-\u2BFF\uFE0F\u200D]|[\u{1F000}-\u{1FAFF}]/u;
const leadEmoji = new Set(Object.entries(flat).filter(([, v]) => typeof v === 'string' && EMOJI.test(v.trimStart()[0] || '')).map(([k]) => k));

const files = [
    'assets/js/app.js', 'assets/js/audit.js', 'assets/js/screensaver.js', 'assets/js/settings_search.js',
    'assets/js/receipt.js',
    ...readdirSync(new URL('../assets/js/core', import.meta.url)).filter((f) => f.endsWith('.js')).map((f) => 'assets/js/core/' + f),
    ...readdirSync(new URL('../assets/js/recipes', import.meta.url)).filter((f) => f.endsWith('.js')).map((f) => 'assets/js/recipes/' + f),
];

const problems = [];
const lineOf = (src, idx) => src.slice(0, idx).split('\n').length;

for (const file of files) {
    const src = readFileSync(new URL(`../${file}`, import.meta.url), 'utf8');
    for (const m of src.matchAll(/\bt\(\s*'([^']+)'/g)) {
        const key = m[1];
        if (!leadEmoji.has(key)) continue;
        const before = src.slice(Math.max(0, m.index - 45), m.index);
        const cut = Math.max(...["'", '"', '`', '>', '}'].map((ch) => before.lastIndexOf(ch)));
        const frag = cut >= 0 ? before.slice(cut + 1) : before;
        if (EMOJI.test(frag)) {
            problems.push(`${file}:${lineOf(src, m.index)}  emoji before t('${key}') — the translation already starts with one`);
        }
    }
}

// index.html: an emoji in the text right before a <tag data-i18n="key"> whose value starts with one.
{
    const html = readFileSync(new URL('../index.html', import.meta.url), 'utf8');
    for (const m of html.matchAll(/data-i18n="([^"]+)"/g)) {
        const key = m[1];
        if (!leadEmoji.has(key)) continue;
        const before = html.slice(0, m.index);
        const tagStart = before.lastIndexOf('<');
        const prevEnd = tagStart >= 0 ? before.lastIndexOf('>', tagStart - 1) : -1;
        const text = before.slice(prevEnd + 1, tagStart);
        if (EMOJI.test(text)) {
            problems.push(`index.html:${lineOf(html, m.index)}  emoji before data-i18n="${key}" — the translation already starts with one`);
        }
    }
}

if (problems.length) {
    console.error('Double emoji found — keep ONE per label (in the translation or in the template):');
    for (const p of problems) console.error('  ' + p);
    process.exit(1);
}
console.log('Double emoji: none');
