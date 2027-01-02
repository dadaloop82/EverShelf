// node scripts/check-chat-spoken.mjs — no browser, no network, no TTS engine.
//
// «Ne resta una, scade venerdì» said by voice used to OPEN the chat sheet: the household had
// to leave the page and read six words. v2.8.2 routes a short reply (under
// `_CHAT_SPOKEN_MAX_WORDS` words, no confirm card, no recipe door, one line) to the same
// voice that asked the question, and the sheet never opens. Everything else keeps the old
// path: a long answer is painted in the sheet from the turn already paid for, and a failed
// call leaves the caller free to open the chat and ask again.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const appSrc = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');

function extract(src, name) {
    const start = src.search(new RegExp('^(async )?function ' + name + '\\(', 'm'));
    assert.notEqual(start, -1, name);
    return src.slice(start, src.indexOf('\n}', start) + 2);
}

/** The source of the six helpers under test, as one script. */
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

// ── 1. How many words count as «short» ────────────────────────────────────────
{
    const threshold = appSrc.match(/^const _CHAT_SPOKEN_MAX_WORDS = (\d+);$/m)[1];
    assert.equal(threshold, '6', 'six words: an answer longer than that is read, not said');
}

// ── 2. `_chatReplyFitsSpeech`: the gate ───────────────────────────────────────
function fitsCtx(extra = {}) {
    const ctx = { window: {}, _nativeTtsBridge: () => null, ...extra };
    runInNewContext(spokenSource(), ctx);
    return ctx;
}
{
    const ctx = fitsCtx();
    // Short, one line, no card: spoken.
    assert.equal(ctx._chatReplyFitsSpeech('Ne resta una, scade venerdì', []), true);
    assert.equal(ctx._chatReplyFitsSpeech('Fatto', undefined), true);
    // The boundary is strict: «under six words». Five is spoken, six is read on screen.
    assert.equal(ctx._chatReplyFitsSpeech('Uno due tre quattro cinque', []), true);
    assert.equal(ctx._chatReplyFitsSpeech('Uno due tre quattro cinque sei', []), false);
    // A confirm card or a list is something to READ and answer: never spoken.
    assert.equal(ctx._chatReplyFitsSpeech('Fatto', [{ type: 'confirm' }]), false);
    // Two lines are a small table, not a sentence.
    assert.equal(ctx._chatReplyFitsSpeech('Uno.\nDue.', []), false);
    // Nothing to say out loud.
    assert.equal(ctx._chatReplyFitsSpeech('', []), false);
    assert.equal(ctx._chatReplyFitsSpeech('   ', []), false);
    // Markdown decoration does not eat the word budget.
    assert.equal(ctx._chatReplyFitsSpeech('**Fatto**', []), true);
    // A recipe door keeps the sheet: the household wants to read the steps.
    assert.equal(fitsCtx({ _looksLikeRecipe: () => true })
        ._chatReplyFitsSpeech('Pasta al pomodoro', []), false);
}

// ── 3. `_chatVoiceAvailable`: is there a voice at all? ────────────────────────
{
    assert.equal(fitsCtx()._chatVoiceAvailable(), false, 'a plain browser page has no speech');
    assert.equal(fitsCtx({ window: { speechSynthesis: {} }, SpeechSynthesisUtterance: function () {} })
        ._chatVoiceAvailable(), true, 'Web Speech counts too');
    assert.equal(fitsCtx({ _nativeTtsBridge: () => ({ speak() {} }) })
        ._chatVoiceAvailable(), true, 'the kiosk and the standalone shell count');
    // The browser has speechSynthesis but no utterance constructor: not a voice.
    assert.equal(fitsCtx({ window: { speechSynthesis: {} } })._chatVoiceAvailable(), false);
}

// ── 4. `_chatAskSpoken`: one server call, spoken OR painted, never twice ───────
function askCtx({ reply, actions = [], apiOk = true, voice = true }) {
    const calls = [];
    const spoken = [];
    const painted = [];
    const ctx = {
        window: {},
        _nativeTtsBridge: () => (voice ? { speak() {} } : null),
        _householdMembersLoad: async () => {},
        chatHistory: [],
        _chatRequestBody: (text, fresh) => ({ message: text, fresh }),
        saveChatHistory: () => calls.push('save'),
        _speakBrowser: (text) => spoken.push(text),
        appendChatBubble: (role, html) => painted.push([role, html]),
        _chatRenderReply: (text, acts) => painted.push(['reply', text, acts]),
        _openChatSheet: (opts) => calls.push(['open', opts]),
        _chatHideWelcome: () => calls.push('welcome'),
        document: { getElementById: () => null, querySelector: () => null },
        api: async (action, params, method, body) => {
            calls.push([action, method, body]);
            return apiOk ? { success: true, reply, actions } : { success: false };
        },
    };
    runInNewContext(spokenSource(), ctx);
    return { ctx, calls, spoken, painted };
}
{
    // A short reply: spoken, kept in the history, the sheet NEVER opens.
    const t = askCtx({ reply: 'Ne resta una, scade venerdì' });
    assert.equal(await t.ctx._chatAskSpoken('quanto ne resta?', true), true);
    assert.deepEqual(t.spoken, ['Ne resta una, scade venerdì'], 'read aloud, word for word');
    assert.equal(t.calls.filter((c) => Array.isArray(c) && c[0] === 'open').length, 0,
        'the chat sheet never opens for a spoken answer');
    assert.equal(t.ctx.chatHistory.length, 2, 'the turn is kept in the thread');
    assert.equal(t.ctx.chatHistory[1].role, 'gemini');
    assert.equal(t.calls.filter((c) => c === 'save').length, 1, 'and saved like any other turn');
    assert.equal(t.painted.length, 0, 'nothing is painted: there is no bubble to see');
}
{
    // A long answer: the sheet opens with the turn we already paid for (ONE api call).
    const t = askCtx({ reply: 'La pasta è finita e il sugo scade tra due giorni, conviene comprarli.' });
    assert.equal(await t.ctx._chatAskSpoken('cosa manca?', true), true);
    assert.equal(t.spoken.length, 0, 'a long answer is not read aloud');
    const apiCalls = t.calls.filter((c) => Array.isArray(c) && c[0] === 'gemini_chat');
    assert.equal(apiCalls.length, 1, 'asking again in the sheet would pay twice for the same turn');
    assert.equal(apiCalls[0][2].fresh, true, 'the fresh flag travels with the request');
    assert.equal(t.painted.filter((p) => p[0] === 'reply').length, 1, 'the reply is painted');
    assert.equal(t.calls.filter((c) => Array.isArray(c) && c[0] === 'open').length, 1,
        'and the sheet is open for it');
}
{
    // A confirm card keeps the sheet even when the sentence is short.
    const t = askCtx({ reply: 'Lo butto?', actions: [{ type: 'confirm' }] });
    assert.equal(await t.ctx._chatAskSpoken('butta il latte', false), true);
    assert.equal(t.spoken.length, 0);
    assert.equal(t.painted.filter((p) => p[0] === 'reply').length, 1);
}
{
    // A failed call answers false: the caller still opens the sheet and asks for real.
    const t = askCtx({ reply: '', apiOk: false });
    assert.equal(await t.ctx._chatAskSpoken('quanto ne resta?', true), false);
    assert.equal(t.spoken.length, 0);
    assert.equal(t.painted.length, 0);
}

// ── 5. `_shelfyHandOverToChat`: the sheet is a fallback, not the default ───────
function handOverCtx({ reply = 'Fatto', voice = true, apiOk = true } = {}) {
    const base = askCtx({ reply, voice, apiOk });
    const opened = [];
    const sent = [];
    const ctx = {
        ...base.ctx,
        _chatStartFresh: async () => base.calls.push('fresh'),
        _openChatSheet: (opts) => opened.push(opts),
        sendChatMessage: (opts) => sent.push(opts),
        setTimeout: (fn) => fn(),
    };
    runInNewContext(spokenSource(), ctx);
    return { ctx, calls: base.calls, spoken: base.spoken, opened, sent };
}
{
    // Voice + short reply: spoken, the sheet is never opened, nothing is typed into it.
    const t = handOverCtx({ reply: 'Ne resta una, scade venerdì' });
    await t.ctx._shelfyHandOverToChat('quanto ne resta?', { fresh: true });
    assert.deepEqual(t.spoken, ['Ne resta una, scade venerdì']);
    assert.equal(t.opened.length, 0, 'a spoken answer does not open the chat');
    assert.equal(t.sent.length, 0);
}
{
    // No voice on this device: the sheet opens and the sentence is typed in, as before.
    const t = handOverCtx({ voice: false });
    await t.ctx._shelfyHandOverToChat('quanto ne resta?');
    assert.equal(t.opened.length, 1, 'without a voice the chat is the only answer');
    assert.equal(t.sent.length, 1, 'and the sentence is asked again from the sheet');
    assert.equal(t.sent[0].fresh, true);
    assert.equal(t.calls.includes('fresh'), true, 'a hand-over starts a new thread');
}
{
    // An empty sentence is a plain «open the chat»: nothing is asked, nothing queued.
    const t = handOverCtx({ voice: true });
    await t.ctx._shelfyHandOverToChat('   ');
    assert.equal(t.opened.length, 1);
    assert.equal(t.sent.length, 0);
}

console.log('check-chat-spoken: OK');

