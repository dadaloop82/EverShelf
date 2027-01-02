// node scripts/check-shelfy-capture-reply.mjs — no browser, no network, no TTS engine.
//
// The household asked SHELFY a question on the phone and got a voice with nothing to read: the
// capture sheet closed on the hand-over and v2.8.2's short answer is spoken WITHOUT opening the
// chat, so the sentence disappeared with the sheet and there was no way to ask again. v2.8.4
// answers in the sheet that asked:
//
//   1. the sheet STAYS: the question is on screen, the answer appears under it in its own
//      bubble, the voice reads it, and the sheet is ready for the next question;
//   2. only an answer that needs a DOOR (a confirm card, a recipe) hands over to the chat —
//      and the capture sheet steps aside before the chat opens over it;
//   3. the microphone stops the previous answer before it listens (nobody wants their own
//      assistant transcribed as the next question) and drops the stale bubble;
//   4. the sentence the house reads exists in all seven locales.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const appSrc = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');
const html = readFileSync(new URL('../index.html', import.meta.url), 'utf8');

function extract(src, name) {
    const start = src.search(new RegExp('^(async )?function ' + name + '\\(', 'm'));
    assert.notEqual(start, -1, name);
    return src.slice(start, src.indexOf('\n}', start) + 2);
}

// ── 1. The answer has a bubble of its own, under the question ───────────────────────────────
assert.match(html, /id="capture-reply"[^>]*\bhidden\b/, 'the answer bubble starts hidden');
assert.match(html, /id="capture-reply"[\s\S]{0,300}id="capture-reply-text"/, 'the bubble carries its own text node');
assert.ok(html.indexOf('id="capture-transcript"') !== -1
    && html.indexOf('id="capture-reply"') > html.indexOf('id="capture-transcript"'),
    'the answer sits under the question');

// ── 2. `_captureShowReply`: paint, go back to listening, invite the next question ───────────
function replyCtx(extra = {}) {
    const nodes = {
        'capture-reply': { hidden: true, scrollIntoView: () => {} },
        'capture-reply-text': { innerHTML: '', textContent: '' },
        'capture-understood': { hidden: false, innerHTML: 'x' },
    };
    const calls = [];
    const ctx = {
        escapeHtml: (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;'),
        formatChatReply: (s) => 'FMT:' + s,
        _captureShowChoices: (rows) => calls.push(['choices', rows]),
        _captureHideFallback: () => calls.push('hideFallback'),
        _captureSetState: (state) => calls.push(['state', state]),
        _captureStatus: (key) => calls.push(['status', key]),
        document: { getElementById: (id) => nodes[id] || null },
        ...extra,
    };
    runInNewContext(extract(appSrc, '_captureShowReply') + '\n' + extract(appSrc, '_captureHideReply'), ctx);
    return { ctx, nodes, calls };
}
{
    const t = replyCtx();
    t.ctx._captureShowReply('La dispensa è vuota: non c\'è nessun prodotto.');
    assert.equal(t.nodes['capture-reply'].hidden, false, 'the answer is on screen');
    assert.equal(t.nodes['capture-reply-text'].innerHTML,
        "FMT:La dispensa è vuota: non c'è nessun prodotto.", 'the answer goes through the chat formatter');
    assert.deepEqual(t.calls.filter((c) => Array.isArray(c) && c[0] === 'state'), [['state', 'idle']],
        'the sheet goes back to idle: the microphone is a control again');
    assert.deepEqual(t.calls.filter((c) => Array.isArray(c) && c[0] === 'status'), [['status', 'capture.ask_again']],
        'and it says the next question is welcome');
    assert.equal(t.calls.includes('hideFallback'), true, 'a stale failure card cannot sit under the answer');

    t.ctx._captureHideReply();
    assert.equal(t.nodes['capture-reply'].hidden, true, 'a new turn drops the old answer');
    assert.equal(t.nodes['capture-reply-text'].textContent, '', 'and its text');
}
{
    // An empty reply paints nothing (no empty bubble with a face and no words).
    const t = replyCtx();
    t.ctx._captureShowReply('   ');
    assert.equal(t.nodes['capture-reply'].hidden, true);
    assert.equal(t.calls.length, 0);
}
// ── 3. `_chatAskSpoken`: the capture surface answers in place, the chat takes the doors ─────
function spokenSource() {
    const constLine = appSrc.match(/^const _CHAT_SPOKEN_MAX_WORDS = \d+;$/m);
    assert.ok(constLine, '_CHAT_SPOKEN_MAX_WORDS must be a top-level const');
    return [
        constLine[0],
        extract(appSrc, '_chatVoiceAvailable'),
        extract(appSrc, '_chatReplyFitsSpeech'),
        extract(appSrc, '_chatHideWelcome'),
        extract(appSrc, '_chatAskSpoken'),
        extract(appSrc, '_shelfyHandOverToChat'),
    ].join('\n\n');
}

function askCtx({ reply = 'La dispensa è vuota.', actions = [], apiOk = true, recipe = false, voice = true } = {}) {
    const calls = [];
    const shown = [];
    const spoken = [];
    const ctx = {
        window: {},
        _nativeTtsBridge: () => (voice ? { speak() {}, stop() {} } : null),
        _householdMembersLoad: async () => {},
        chatHistory: [],
        _chatRequestBody: (text, fresh) => ({ message: text, fresh }),
        saveChatHistory: () => calls.push('save'),
        _speakBrowser: (text) => spoken.push(text),
        appendChatBubble: (role, html) => calls.push(['bubble', role, html]),
        _chatRenderReply: (text, acts) => calls.push(['reply', text, acts]),
        _chatHideWelcome: () => calls.push('welcome'),
        _openChatSheet: (opts) => calls.push(['open', opts]),
        _closeCaptureSheet: () => calls.push('closeCapture'),
        _captureShowReply: (text) => shown.push(text),
        _looksLikeRecipe: () => recipe,
        _chatStartFresh: async () => calls.push('fresh'),
        sendChatMessage: () => calls.push('send'),
        setTimeout: (fn) => fn(),
        document: { getElementById: () => null, querySelector: () => null },
        api: async (action, params, method, body) => {
            calls.push([action, method, body]);
            return apiOk ? { success: true, reply, actions } : { success: false };
        },
    };
    runInNewContext(spokenSource(), ctx);
    return { ctx, calls, shown, spoken };
}
{
    // Asked from SHELFY's sheet: shown there, spoken, the chat is never opened, the sheet stays.
    const t = askCtx({ reply: 'Ne resta una, scade venerdì' });
    assert.equal(await t.ctx._chatAskSpoken('quanto ne resta?', true, 'capture'), true);
    assert.deepEqual(t.shown, ['Ne resta una, scade venerdì'], 'the answer appears in the capture sheet');
    assert.deepEqual(t.spoken, ['Ne resta una, scade venerdì'], 'and the voice reads it');
    assert.equal(t.calls.includes('closeCapture'), false, 'the sheet is NOT closed: the house can ask again');
    assert.equal(t.calls.filter((c) => Array.isArray(c) && c[0] === 'open').length, 0,
        'the chat never opens over the sheet');
    assert.equal(t.ctx.chatHistory.length, 2, 'the turn is kept in the thread');
}
{
    // A LONG answer is still read in the capture sheet: the household asked by voice.
    const t = askCtx({ reply: 'La pasta è finita e il sugo scade tra due giorni, conviene comprarli.' });
    assert.equal(await t.ctx._chatAskSpoken('cosa manca?', true, 'capture'), true);
    assert.equal(t.shown.length, 1, 'a real sentence is shown where it was asked');
    assert.equal(t.spoken.length, 1, 'and read aloud');
    assert.equal(t.calls.filter((c) => Array.isArray(c) && c[0] === 'open').length, 0);
}
{
    // A confirm card is a TAP: that lives in the chat, and the capture sheet steps aside.
    const t = askCtx({ reply: 'Lo butto?', actions: [{ type: 'confirm' }] });
    assert.equal(await t.ctx._chatAskSpoken('butta il latte', true, 'capture'), true);
    assert.equal(t.shown.length, 0, 'a card is never squeezed into the capture bubble');
    assert.equal(t.calls.includes('closeCapture'), true, 'the capture sheet closes before the chat opens');
    assert.equal(t.calls.filter((c) => Array.isArray(c) && c[0] === 'open').length, 1, 'the chat takes it');
    assert.equal(t.calls.filter((c) => Array.isArray(c) && c[0] === 'reply').length, 1, 'with the reply painted');
}
{
    // A recipe is a document with a door of its own (transfer to Recipes): the chat too.
    const t = askCtx({ reply: 'Pasta al pomodoro', recipe: true });
    assert.equal(await t.ctx._chatAskSpoken('cosa cucino?', true, 'capture'), true);
    assert.equal(t.shown.length, 0);
    assert.equal(t.calls.includes('closeCapture'), true);
}
{
    // The OTHER surface keeps v2.8.2: from the chat, a short answer is spoken and no sheet opens.
    const t = askCtx({ reply: 'Fatto' });
    assert.equal(await t.ctx._chatAskSpoken('quanto ne resta?', true, 'chat'), true);
    assert.deepEqual(t.spoken, ['Fatto']);
    assert.equal(t.shown.length, 0, 'nothing is painted in a sheet that is not open');
    assert.equal(t.calls.filter((c) => Array.isArray(c) && c[0] === 'open').length, 0);
}
{
    // A failed call answers false, so the caller still opens the chat and asks for real.
    const t = askCtx({ apiOk: false });
    assert.equal(await t.ctx._chatAskSpoken('quanto ne resta?', true, 'capture'), false);
    assert.equal(t.shown.length, 0);
    assert.equal(t.calls.includes('closeCapture'), false);
}
// ── 4. `_shelfyHandOverToChat` with `fromCapture`: the sheet stays, or steps aside ──────────
{
    const t = askCtx({ reply: 'La dispensa è vuota.' });
    await t.ctx._shelfyHandOverToChat('cosa ho nella dispensa?', { fresh: true, fromCapture: true });
    assert.deepEqual(t.shown, ['La dispensa è vuota.'], 'the answer is read in the capture sheet');
    assert.equal(t.calls.includes('closeCapture'), false, 'and the sheet is still there');
    assert.equal(t.calls.filter((c) => Array.isArray(c) && c[0] === 'open').length, 0);
}
{
    // No voice on this device: the chat is the only surface, and the capture sheet steps aside.
    const t = askCtx({ voice: false });
    await t.ctx._shelfyHandOverToChat('cosa ho nella dispensa?', { fresh: true, fromCapture: true });
    assert.equal(t.calls.includes('closeCapture'), true, 'the capture sheet closes before the chat');
    assert.equal(t.calls.filter((c) => Array.isArray(c) && c[0] === 'open').length, 1, 'the chat opens');
    assert.equal(t.calls.includes('send'), true, 'and the sentence is asked there');
}

// ── 5. The microphone never transcribes the answer that is still being spoken ───────────────
{
    const startVoice = extract(appSrc, '_captureStartVoice');
    assert.match(startVoice, /_ttsStop\(\);/, 'a new sentence silences the previous answer');
    assert.match(startVoice, /_captureHideReply\(\);/, 'and drops its bubble');
    const stop = extract(appSrc, '_ttsStop');
    assert.match(stop, /bridge\.stop\(\)/, 'the native bridge is stopped');
    assert.match(stop, /speechSynthesis\.cancel\(\)/, 'the browser voice is cancelled too');
    assert.match(extract(appSrc, '_closeCaptureSheet'), /_captureHideReply\(\);/,
        'closing the sheet leaves no answer behind');
    assert.match(extract(appSrc, '_captureSubmit'), /_captureHideReply\(\);/,
        'a new sentence is a new turn');
    // A model thinks longer than a pantry lookup: the sheet says «sto elaborando» and does not
    // declare the turn lost after the 15 s a lookup gets.
    assert.match(extract(appSrc, '_captureHandOverToAi'), /_captureWatchdogStart\(CAPTURE_AI_TIMEOUT_MS\)/,
        'the AI turn gets a deadline of its own');
    assert.match(appSrc, /if \(timeoutMs > 0\) arm\(timeoutMs,/, 'the watchdog can run without a deadline');
}

// ── 6. Every locale carries the sentence (and no locale still says «Gratis» as a budget) ────
for (const lang of ['it', 'en', 'de', 'fr', 'es', 'zh', 'pt']) {
    const doc = JSON.parse(readFileSync(new URL(`../translations/${lang}.json`, import.meta.url), 'utf8'));
    assert.ok(doc.capture && doc.capture.ask_again, `${lang}: capture.ask_again missing`);
    assert.equal(doc.settings.info.cost_local, undefined,
        `${lang}: a «free» budget pill is not a sentence the app shows any more`);
}

console.log('PASS — SHELFY answers in its own sheet, out loud, and listens again (v2.8.4)');


