/**
 * EverShelf — Modular, Cached & Debounced Category Classifier.
 *
 * Zero-DOM core module that prevents typing freezes on `page-product-form`
 * (and any future form) by:
 *   1. Embedding static category label descriptions ONCE (single-flight) and
 *      reusing their vectors across every query (~15x less main-thread ONNX work).
 *   2. Bounding the result cache (LRU eviction) so long-running PWAs/kiosks
 *      never grow memory unboundedly.
 *   3. Debouncing heavy async embedding fallbacks while keeping instant
 *      synchronous vocabulary lookups responsive, with a monotonic sequence
 *      guard to discard stale out-of-order results.
 */
(function (root) {
    'use strict';

    function defaultToVector(t, meanPoolFn) {
        if (!t) return new Float32Array(0);
        if (t.dims && typeof meanPoolFn === 'function') return meanPoolFn(t);
        if (t instanceof Float32Array) return t;
        return new Float32Array(t.data != null ? t.data : t);
    }

    function defaultCosineSim(a, b) {
        let dot = 0, na = 0, nb = 0;
        const n = Math.min(a.length, b.length);
        for (let i = 0; i < n; i++) {
            dot += a[i] * b[i];
            na += a[i] * a[i];
            nb += b[i] * b[i];
        }
        const denom = Math.sqrt(na) * Math.sqrt(nb);
        return denom > 0 ? (dot / denom) : 0;
    }

    /**
     * Create a reusable embedding classifier with single-flight cached label
     * vectors and bounded LRU result cache.
     */
    function createEmbeddingCategoryClassifier(opts) {
        const o = opts || {};
        const minScore = typeof o.minScore === 'number' ? o.minScore : 0.30;
        const maxCache = typeof o.maxCache === 'number' ? Math.max(16, o.maxCache) : 200;
        const ignoreLabel = o.ignoreLabel !== undefined ? o.ignoreLabel : 'altro';
        const getDescriptions = typeof o.getDescriptions === 'function'
            ? o.getDescriptions
            : () => (o.descriptions || {});
        const getPipeline = typeof o.getPipeline === 'function' ? o.getPipeline : async () => null;
        const meanPoolFn = typeof o.meanPool === 'function' ? o.meanPool : null;
        const cosineFn = typeof o.cosineSim === 'function' ? o.cosineSim : defaultCosineSim;

        const cache = new Map();
        let labelIndexKey = '';
        let labelIndex = null;       // { labels: string[], vectors: Float32Array[] }
        let labelIndexPromise = null;

        function computeDescriptionsKey(desc) {
            const keys = Object.keys(desc);
            return keys.map(k => `${k}:${desc[k]}`).join('|');
        }

        async function ensureLabelVectors(pipe, desc) {
            const dKey = computeDescriptionsKey(desc);
            if (labelIndex && labelIndexKey === dKey) {
                return labelIndex;
            }
            if (labelIndexPromise && labelIndexKey === dKey) {
                return labelIndexPromise;
            }
            labelIndexKey = dKey;
            const labels = Object.keys(desc);
            const texts = labels.map(l => String(desc[l] || ''));
            if (!labels.length) {
                labelIndex = { labels: [], vectors: [] };
                return labelIndex;
            }
            const p = Promise.resolve(pipe(texts, { pooling: 'mean', normalize: true })).then((out) => {
                const vectors = labels.map((_, i) => defaultToVector(out[i], meanPoolFn));
                labelIndex = { labels, vectors };
                labelIndexPromise = null;
                return labelIndex;
            }).catch((err) => {
                labelIndexPromise = null;
                throw err;
            });
            labelIndexPromise = p;
            return p;
        }

        function cacheGet(key) {
            if (!cache.has(key)) return undefined;
            const val = cache.get(key);
            // Refresh LRU recency
            cache.delete(key);
            cache.set(key, val);
            return val;
        }

        function cacheSet(key, val) {
            if (cache.has(key)) cache.delete(key);
            else if (cache.size >= maxCache) {
                const oldest = cache.keys().next().value;
                if (oldest !== undefined) cache.delete(oldest);
            }
            cache.set(key, val);
        }

        return {
            async classify(productName) {
                const key = String(productName || '').toLowerCase().trim();
                if (!key) return null;
                const hit = cacheGet(key);
                if (hit !== undefined) return hit;

                const pipe = await getPipeline();
                if (!pipe) return null;

                const desc = getDescriptions() || {};
                const idx = await ensureLabelVectors(pipe, desc);
                if (!idx || !idx.labels.length) return null;

                // Embed ONLY the single query text (label vectors are pre-cached)
                const out = await pipe([key], { pooling: 'mean', normalize: true });
                const rawQuery = Array.isArray(out) ? out[0] : (out && out[0] !== undefined ? out[0] : out);
                const queryVec = defaultToVector(rawQuery, meanPoolFn);

                let bestLabel = null;
                let bestSim = 0;
                for (let i = 0; i < idx.labels.length; i++) {
                    const sim = cosineFn(queryVec, idx.vectors[i]);
                    if (sim > bestSim) {
                        bestSim = sim;
                        bestLabel = idx.labels[i];
                    }
                }
                const result = (bestSim >= minScore && bestLabel !== ignoreLabel) ? bestLabel : null;
                cacheSet(key, result);
                return result;
            },
            clearCache() {
                cache.clear();
            },
            invalidateLabels() {
                labelIndex = null;
                labelIndexKey = '';
                labelIndexPromise = null;
            },
            getStats() {
                return { cacheSize: cache.size, labelsCached: !!(labelIndex && labelIndex.labels.length) };
            },
        };
    }

    /**
     * Debounced, stale-safe hybrid sync+async classifier for text inputs.
     * Runs `syncClassify` immediately; only schedules `asyncClassify` after
     * `delayMs` of typing pause, discarding stale results via monotonic `seq`.
     */
    function createDebouncedClassifier(opts) {
        const o = opts || {};
        const delayMs = typeof o.delayMs === 'number' ? Math.max(0, o.delayMs) : 500;
        const minLen = typeof o.minLen === 'number' ? o.minLen : 3;
        const syncClassify = typeof o.syncClassify === 'function' ? o.syncClassify : () => null;
        const asyncClassify = typeof o.asyncClassify === 'function' ? o.asyncClassify : null;
        const onResult = typeof o.onResult === 'function' ? o.onResult : () => {};
        const setTimer = typeof o.setTimer === 'function' ? o.setTimer : (fn, ms) => setTimeout(fn, ms);
        const clearTimer = typeof o.clearTimer === 'function' ? o.clearTimer : (id) => clearTimeout(id);

        let timerId = null;
        let seq = 0;

        function cancel() {
            seq++;
            if (timerId !== null) {
                clearTimer(timerId);
                timerId = null;
            }
        }

        function schedule(name, brand) {
            cancel();
            const clean = String(name || '').trim();
            if (clean.length < minLen) return;

            const syncHit = syncClassify(clean, String(brand || '').trim());
            if (syncHit) {
                onResult(syncHit, 'sync');
                return;
            }
            if (!asyncClassify) return;

            const mySeq = seq;
            timerId = setTimer(() => {
                timerId = null;
                if (mySeq !== seq) return;
                Promise.resolve(asyncClassify(clean)).then((hit) => {
                    if (mySeq !== seq || !hit) return;
                    onResult(hit, 'async');
                }).catch(() => {});
            }, delayMs);
        }

        return { schedule, cancel };
    }

    root.createEmbeddingCategoryClassifier = createEmbeddingCategoryClassifier;
    root.createDebouncedClassifier = createDebouncedClassifier;
})(typeof globalThis !== 'undefined' ? globalThis : window);
