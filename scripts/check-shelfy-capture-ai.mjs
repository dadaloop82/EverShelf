// node scripts/check-shelfy-capture-ai.mjs — no browser or network needed.
//
// «Ciao come stai» is not a pantry command, and it must not be answered as one. `_captureParse()`
// gives ANY leftover text the `consume` intent (confidence 0.6 — a guess, not a command word), so
// a greeting used to fall through to `capture.no_product`: «Ho capito: «Ciao come stai» — ma il
// comando non è andato a buon fine» with a button offering to ADD «Ciao come stai» to the pantry.
//
// v2.8.1 marks that guess (`inferred`) and routes it to SHELFY's chat — the phone's own model when
// that is the provider — instead of the failure card. This check pins the contract:
//   1. a sentence with no command word is `inferred`, a command word is not;
//   2. an inferred sentence with nothing in the pantry goes to the AI, never to `no_product`;
//   3. with no AI on the install the card says it did not understand and offers no «add» door;
//   4. a real command with a missing product keeps the «add» door of v2.7.0.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const appSrc = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');

function extract(src, name) {
    const start = src.search(new RegExp('^(async )?function ' + name + '\\(', 'm'));
    assert.notEqual(start, -1, name);
    return src.slice(start, src.indexOf('\n}', start) + 2);
}

// The vocabulary is DATA on the server (api/vocab/<lang>.json): here it is stubbed to the two
// facts the parser needs — which words are command words, and which words are filler.
const STRIP = (text, word) => {
    const w = String(word || '').trim();
    if (!w) return text;
    const esc = w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return text.replace(new RegExp('(^|\\s)' + esc + '(?=\\s|$)', 'g'), '$1');
};
const VOCAB = {
    vocabCaptureLexicon: () => ({
        intent: {}, numbers: {}, units: {},
        stop_words: ['il', 'lo', 'la', 'un', 'una', 'ho', 'di', 'della'],
    }),
    _captureMatchIntent: (lower) => {
        if (/\b(usato|mangiato|bevuto|finito)\b/.test(lower)) return 'consume';
        if (/\b(aggiungi|metti|compra)\b/.test(lower)) return 'add';
        return '';
    },
    _captureIntentWords: () => ({
        consume: ['ho usato', 'usato', 'ho mangiato', 'mangiato'],
        add: ['aggiungi', 'metti', 'compra'],
    }),
    _captureFractions: () => [],
    _captureAllWords: () => [],
    _captureHasWord: () => false,
    _captureStripWord: STRIP,
    _captureFindUnit: () => null,
};

function captureCtx(extra = {}) {
    const calls = { handover: [], notUnderstood: [], understood: [] };
    const ctx = {
        ...VOCAB,
        _captureTurnId: 0,
        _captureSetState: () => {},
        _captureStatus: () => {},
        _capturePhase: () => {},
        _captureTrace: () => {},
        _captureShowTranscript: () => {},
        _captureShowChoices: () => {},
        _captureShowUnderstood: (p) => { calls.understood.push(p && p.product); },
        _captureHideFallback: () => {},
        _captureHideReply: () => {},
        _captureWatchdogStop: () => {},
        _captureWatchdogStart: () => {},
        CAPTURE_AI_TIMEOUT_MS: 60000,
        _closeCaptureSheet: () => {},
        _captureFindProducts: async () => [],
        _capturePantryIsEmpty: async () => false,
        _captureNotUnderstood: (key, params) => { calls.notUnderstood.push([key, params || null]); },
        _shelfyHandOverToChat: (text, opts) => { calls.handover.push([text, opts || null]); },
        _shelfyRunConsume: () => { calls.consume = true; },
        _shelfyAddShopping: () => {},
        _shelfyOpenAdd: () => {},
        _medOn: () => false,
        setTimeout: (fn) => { fn(); },
        ...extra,
    };
    runInNewContext(extract(appSrc, '_captureParse'), ctx);
    runInNewContext(extract(appSrc, '_captureIsActionable'), ctx);
    runInNewContext(extract(appSrc, '_captureHandOverToAi'), ctx);
    runInNewContext(extract(appSrc, '_captureSubmit'), ctx);
    return { ctx, calls };
}

// 1. The parser says which parses are a GUESS.
{
    const { ctx } = captureCtx();
    const chat = ctx._captureParse('Ciao come stai');
    assert.equal(chat.intent, 'consume', 'a leftover phrase still gets the consume guess');
    assert.equal(chat.confidence, 0.6);
    assert.equal(chat.inferred, true, 'no command word → the intent is inferred');
    assert.equal(chat.product, 'ciao come stai');

    const cmd = ctx._captureParse('ho usato una mela');
    assert.equal(cmd.intent, 'consume');
    assert.equal(cmd.confidence, 1, 'a command word is a command');
    assert.equal(cmd.inferred, false, 'an explicit command is never inferred');

    const add = ctx._captureParse('aggiungi il latte');
    assert.equal(add.intent, 'add');
    assert.equal(add.inferred, false);

    const empty = ctx._captureParse('   ');
    assert.equal(empty.inferred, false);
}

// 2. An inferred sentence the pantry does not know goes to the AI, and says nothing about a
//    failed command or about adding «Ciao come stai» to the pantry.
for (const said of ['Ciao come stai', 'Ciao']) {
    const { ctx, calls } = captureCtx({ _chatAgentAvailable: () => true });
    await ctx._captureSubmit(said);
    assert.deepEqual(calls.notUnderstood, [], `«${said}» is not a failed command`);
    assert.equal(calls.handover.length, 1, `«${said}» reaches the AI`);
    assert.equal(calls.handover[0][0], said, 'the sentence travels whole');
    // The VM has its own Object prototype: compare the fields, not the realm's object.
    assert.equal(calls.handover[0][1] && calls.handover[0][1].fresh, true,
        'a new request starts a fresh chat');
    assert.deepEqual(calls.understood, [],
        'a guessed parse is never painted as «Ho capito: …» above the chat handover');
}

// 3. No AI on this install: the honest «non ho capito» card, with no «add» door.
{
    const { ctx, calls } = captureCtx({ _chatAgentAvailable: () => false });
    await ctx._captureSubmit('Ciao come stai');
    assert.deepEqual(calls.handover, [], 'nobody to hand the sentence to');
    assert.deepEqual(calls.notUnderstood, [['capture.not_understood', null]],
        'not understood — and no product name, so the card offers no «add» door');
    assert.equal(calls.notUnderstood.length, 1);
    assert.equal(calls.notUnderstood[0][1], null, 'no name travels, so the add door stays hidden');
}

// 4. A real command naming a product the pantry does not have keeps the v2.7.0 door.
{
    const { ctx, calls } = captureCtx({ _chatAgentAvailable: () => true });
    await ctx._captureSubmit('ho usato il dragonfruit');
    assert.deepEqual(calls.handover, [], 'an understood command is not a chat request');
    assert.equal(calls.notUnderstood.length, 1);
    assert.equal(calls.notUnderstood[0][0], 'capture.no_product');
    assert.equal(calls.notUnderstood[0][1] && calls.notUnderstood[0][1].name, 'dragonfruit',
        'the spoken name travels to the add door');
    assert.deepEqual(calls.understood, ['dragonfruit'], 'an understood command still shows its chips');
}

// 5. The handover needs an agent: a chat button nobody could honour is not a door.
{
    const fnSrc = extract(appSrc, '_captureHandOverToAi');
    assert.match(fnSrc, /if \(!said \|\| !_chatAgentAvailable\(\)\) return false;/, 'no AI → no handover');
    // v2.8.4: the sheet is NOT closed here any more — the answer is read under the question and
    // the household can ask again. `_shelfyHandOverToChat` steps aside only for the chat.
    assert.match(fnSrc, /fromCapture: true/, 'the surface travels with the hand-over');
    assert.doesNotMatch(fnSrc, /_closeCaptureSheet\(\);/, 'the capture sheet stays open for its answer');
    const submitSrc = extract(appSrc, '_captureSubmit');
    assert.match(submitSrc, /if \(parsed\.inferred\) \{[\s\S]{0,200}_captureNotUnderstood\('capture\.not_understood'\)/,
        'the inferred tail falls back to «not understood», never to no_product');
}

console.log('SHELFY capture → AI: a sentence that is not a command reaches the model (v2.8.1)');

