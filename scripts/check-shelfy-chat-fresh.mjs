// node scripts/check-shelfy-chat-fresh.mjs — no browser or network needed.
//
// A handover from SHELFY to the chat now starts a NEW conversation: the sentence is a request
// of its own. The recipe intent already wiped the thread (`{ fresh: true }`), while «Continua
// nella Chat» and the cooking voice reopened yesterday's one, so the model kept inventing from
// that context instead of the live pantry. `_shelfyHandOverToChat()` defaults to fresh; the
// opt-out `{ fresh: false }` is the only way to continue the open thread.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const appSrc = readFileSync(new URL('../assets/js/app.js', import.meta.url), 'utf8');

function extract(src, name) {
    const start = src.search(new RegExp('^(async )?function ' + name + '\\(', 'm'));
    assert.notEqual(start, -1, name);
    return src.slice(start, src.indexOf('\n}', start) + 2);
}

const fnSrc = extract(appSrc, '_shelfyHandOverToChat');
assert.match(fnSrc, /const fresh = opts\.fresh !== false;/, 'a handover starts fresh by default');

function harness({ voice = false } = {}) {
    const calls = [];
    const input = { value: '' };
    const ctx = {
        _chatStartFresh: async () => { calls.push('fresh'); },
        _openChatSheet: (o) => { calls.push('open:' + String(o && o.fresh)); },
        sendChatMessage: (o) => { calls.push('send:' + String(o && o.fresh)); },
        // v2.8.2: with a voice the short answer is spoken instead of opening the sheet
        // (its own contract: scripts/check-chat-spoken.mjs). Here the device has none.
        _chatVoiceAvailable: () => voice,
        _chatAskSpoken: async (text, fresh) => { calls.push('spoken:' + String(fresh)); return true; },
        setTimeout: (fn) => { fn(); },
        document: { getElementById: () => input },
    };
    runInNewContext(fnSrc, ctx);
    return { ctx, calls, input };
}

// 1. No opts (the «Continua nella Chat» fallback): the old thread is wiped and the new ask is fresh.
{
    const { ctx, calls, input } = harness();
    await ctx._shelfyHandOverToChat('cosa posso cucinare oggi?');
    assert.deepEqual(calls, ['fresh', 'open:true', 'send:true'], 'the thread is wiped, then the ask goes out fresh');
    assert.equal(input.value, 'cosa posso cucinare oggi?', 'the sentence is written in the field');
}

// 2. The recipe intent passes `{ fresh: true }` explicitly — same result.
{
    const { ctx, calls } = harness();
    await ctx._shelfyHandOverToChat('ricetta con le uova', { fresh: true });
    assert.deepEqual(calls, ['fresh', 'open:true', 'send:true']);
}

// 3. An explicit `{ fresh: false }` is the only way to continue the open thread.
{
    const { ctx, calls } = harness();
    await ctx._shelfyHandOverToChat('continua', { fresh: false });
    assert.deepEqual(calls, ['open:false', 'send:false'], '_chatStartFresh() is skipped');
}

// 4. The two SHELFY doors do not opt out: «Continua nella Chat» and the cooking voice hand over
//    with no opts (the fresh default). The recipe intent keeps its explicit `fresh: true`.
{
    const fallback = extract(appSrc, '_captureContinueInChat');
    assert.match(fallback, /_shelfyHandOverToChat\(text\)/, '«Continua nella Chat» uses the fresh default');
    assert.equal(/\{\s*fresh\s*:\s*false\s*\}/.test(fallback), false);
    const dispatch = extract(appSrc, '_cookingVoiceDispatch');
    assert.match(dispatch, /_shelfyHandOverToChat\(said\)/, 'the cooking voice uses the fresh default');
    assert.match(appSrc, /_shelfyHandOverToChat\(text, \{ fresh: true \}\)/, 'the recipe intent stays explicit');
}

// 5. With a voice on the device the handover can answer out loud and never open the sheet.
{
    const { ctx, calls } = harness({ voice: true });
    await ctx._shelfyHandOverToChat('quante uova ho?');
    assert.deepEqual(calls, ['fresh', 'spoken:true'],
        'a spoken short answer replaces the sheet, still on a fresh thread');
}

console.log('SHELFY chat handover: all checks hold');
