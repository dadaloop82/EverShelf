import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const src = fs.readFileSync(new URL('../assets/js/core/category_classifier.js', import.meta.url), 'utf8');
const ctx = { console, Math, Object, Array, Map, Float32Array, Promise, setTimeout, clearTimeout };
ctx.globalThis = ctx;
vm.runInNewContext(src, ctx);

const { createEmbeddingCategoryClassifier, createDebouncedClassifier } = ctx;

// 1. Static label vectors are embedded ONCE (single-flight), then only 1 query string per call
{
    let pipeCalls = 0;
    let totalTextsEmbedded = 0;
    const vecMap = {
        'dairy milk cheese': new Float32Array([1, 0, 0]),
        'vegetables greens': new Float32Array([0, 1, 0]),
        'other misc': new Float32Array([0, 0, 1]),
        'brussels sprouts': new Float32Array([0.05, 0.98, 0]),
        'cheddar': new Float32Array([0.96, 0.04, 0]),
    };
    const fakePipe = async (texts) => {
        pipeCalls++;
        totalTextsEmbedded += texts.length;
        return texts.map(t => vecMap[t] || new Float32Array([0, 0, 1]));
    };

    const clf = createEmbeddingCategoryClassifier({
        descriptions: {
            latticini: 'dairy milk cheese',
            verdura: 'vegetables greens',
            altro: 'other misc',
        },
        getPipeline: async () => fakePipe,
        maxCache: 2,
    });

    const r1 = await clf.classify('Brussels sprouts');
    assert.equal(r1, 'verdura');
    assert.equal(pipeCalls, 2); // 1 for 3 labels + 1 for 1 query
    assert.equal(totalTextsEmbedded, 4);

    // Second query reuses cached label vectors -> only 1 text embedded!
    const r2 = await clf.classify('Cheddar');
    assert.equal(r2, 'latticini');
    assert.equal(pipeCalls, 3);
    assert.equal(totalTextsEmbedded, 5); // 4 + 1 (NOT +4!)

    // Repeat query hits LRU cache -> 0 pipe calls!
    const r3 = await clf.classify('cheddar');
    assert.equal(r3, 'latticini');
    assert.equal(pipeCalls, 3);
    assert.equal(clf.getStats().cacheSize, 2);
}

// 2. Debounced classifier collapses rapid keystrokes & discards stale out-of-order results
{
    let pendingFn = null;
    let asyncCalls = [];
    const resolvers = [];
    const results = [];

    const deb = createDebouncedClassifier({
        delayMs: 500,
        setTimer: (fn) => { pendingFn = fn; return 1; },
        clearTimer: () => { pendingFn = null; },
        syncClassify: (name) => (name === 'milk' ? 'latticini' : null),
        asyncClassify: (name) => {
            asyncCalls.push(name);
            return new Promise((resolve) => resolvers.push(resolve));
        },
        onResult: (cat, srcMode) => results.push({ cat, srcMode }),
    });

    // Rapid typing -> only last keystroke runs after debounce
    deb.schedule('Bru');
    deb.schedule('Brus');
    deb.schedule('Brussels');
    assert.equal(asyncCalls.length, 0);
    pendingFn();
    assert.deepEqual(asyncCalls, ['Brussels']);

    // User types more before 'Brussels' resolves -> stale result must be ignored!
    deb.schedule('Brussels sprouts');
    pendingFn();
    assert.deepEqual(asyncCalls, ['Brussels', 'Brussels sprouts']);

    // Resolve the STALE first call AFTER the second call started
    resolvers[0]('carne');
    await Promise.resolve();
    assert.equal(results.length, 0, 'stale async result must be discarded');

    // Resolve the CURRENT call
    resolvers[1]('verdura');
    await Promise.resolve();
    assert.equal(results.length, 1);
    assert.equal(results[0].cat, 'verdura');
    assert.equal(results[0].srcMode, 'async');

    // Sync match resolves immediately with 0 timers
    deb.schedule('milk');
    assert.equal(results.length, 2);
    assert.equal(results[1].cat, 'latticini');
    assert.equal(results[1].srcMode, 'sync');

    // Cancel prevents pending debounced call
    deb.schedule('mystery food');
    deb.cancel();
    assert.equal(pendingFn, null);
}

console.log('PASS: all modular category classifier & debounce checks passed.');
