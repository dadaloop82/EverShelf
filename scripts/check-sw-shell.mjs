// node scripts/check-sw-shell.mjs — no browser, no network, no service worker runtime.
//
// The offline shell is the only thing between a household with no Wi-Fi and a blank page, and
// it fails SILENTLY: `cache.addAll()` rejects as a whole (one 404 empties the entire shell, and
// `sw.js` swallows that rejection on purpose), and a file left out of `SHELL` is simply absent
// the one time it is needed. So the list is checked, entry by entry, against what `index.html`
// really asks for and against the disk.
//
// The second half runs `sw.js` itself in a sandbox with a fake Cache API: install the shell,
// then boot the page OFFLINE and assert the stamped request (`app.js?v=20270103a`) is answered
// by the file the shell precached without the stamp. That lookup used to miss, which is the
// whole reason the stamp is handled here.
import { readFileSync, existsSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const root = new URL('..', import.meta.url);
const read = (rel) => readFileSync(new URL(rel, root), 'utf8');

const swSrc = read('sw.js');
const indexHtml = read('index.html');

// ── 1. The list itself ────────────────────────────────────────────────────────
const listStart = swSrc.indexOf('const SHELL = [');
assert.notEqual(listStart, -1, 'sw.js must declare the shell');
const listEnd = swSrc.indexOf('];', listStart);
const shell = [...swSrc.slice(listStart, listEnd).matchAll(/BASE \+ '([^']+)'/g)].map((m) => m[1]);
const shellSet = new Set(shell);

assert.ok(shell.length >= 40, `the shell looks truncated (${shell.length} entries)`);
assert.equal(shellSet.size, shell.length, 'a duplicated entry wastes a slot in the precache');
assert.deepEqual(shell.filter((p) => p.includes('?')), [],
    'the shell is precached WITHOUT the ?v= stamp — the offline lookup strips it from the request');

// ── 2. Every asset the page needs to boot is in it ────────────────────────────
{
    const wanted = new Set();
    for (const m of indexHtml.matchAll(/(?:src|href)="(assets\/[^"?]+)/g)) wanted.add(m[1]);
    assert.ok(wanted.size >= 25, `index.html references ${wanted.size} local assets — too few to be real`);
    const missing = [...wanted].filter((p) => !shellSet.has(p));
    assert.deepEqual(missing, [],
        `index.html asks for ${missing.join(', ')} and the offline shell does not precache it`);
}

// ── 3. Everything in it exists on disk ────────────────────────────────────────
{
    const gone = shell.filter((p) => !existsSync(new URL(p, root)));
    assert.deepEqual(gone, [],
        `the shell precaches ${gone.join(', ')} which is not in the repository — cache.addAll() rejects as a whole and the shell would be EMPTY`);
}

// ── 4. The offline boot, through the real sw.js ───────────────────────────────
const BASE = '/dispensa/';
const ORIGIN = 'https://pantry.test';

class FakeRequest {
    constructor(url, init = {}) {
        this.url = new URL(String(url), ORIGIN).href;
        this.method = String(init.method || 'GET').toUpperCase();
        this.mode = init.mode || 'no-cors';
        this.cache = init.cache;
    }
}

const norm = (x) => (typeof x === 'string' ? new URL(x, ORIGIN).href : x.url);

function makeCaches() {
    const store = new Map();
    const entryOf = (name) => {
        if (!store.has(name)) store.set(name, new Map());
        return store.get(name);
    };
    return {
        _store: store,
        async open(name) {
            const entries = entryOf(name);
            return {
                // `cache.addAll()` is atomic in a real browser: one failure and nothing is stored.
                async addAll(requests) {
                    const staged = [];
                    for (const r of requests) {
                        if (!existsSync(new URL(new URL(r.url).pathname.slice(BASE.length), root))) {
                            throw new TypeError('not a file: ' + r.url);
                        }
                        staged.push([r.url, { body: 'precache:' + r.url, ok: true, type: 'basic', status: 200 }]);
                    }
                    for (const [k, v] of staged) entries.set(k, { ...v, clone() { return { ...v }; } });
                },
                async put(request, response) {
                    entries.set(norm(request), { body: response.body, ok: true, type: 'basic', status: 200 });
                },
                async match(request) { return entries.get(norm(request)); },
                async keys() { return [...entries.keys()].map((u) => ({ url: u })); },
                async delete(key) { return entries.delete(norm(key)); },
            };
        },
        async keys() { return [...store.keys()]; },
        async delete(name) { return store.delete(name); },
        async match(request) {
            const key = norm(request);
            for (const entries of store.values()) {
                const hit = entries.get(key);
                if (hit) return hit;
            }
            return undefined;
        },
    };
}

const handlers = {};
const cacheApi = makeCaches();
const self = {
    location: new URL(ORIGIN + BASE + 'sw.js'),
    addEventListener: (type, fn) => { handlers[type] = fn; },
    skipWaiting: async () => {},
    clients: { claim: async () => {}, matchAll: async () => [], openWindow: async () => {} },
    registration: { showNotification: async () => {} },
};
runInNewContext(swSrc, {
    self,
    caches: cacheApi,
    // OFFLINE: every network request fails, exactly like a phone with no Wi-Fi.
    fetch: async () => { throw new TypeError('offline'); },
    Request: FakeRequest,
    Response: class { constructor(body) { this.body = body; } },
    URL,
    console,
    setTimeout,
});

/** Fire one lifecycle event and wait for its `waitUntil` work. */
async function fire(type, extra = {}) {
    const pending = [];
    handlers[type]({ ...extra, waitUntil: (p) => pending.push(p) });
    await Promise.all(pending);
}

/** One same-origin GET the page made while offline: the answer, or null when nothing came. */
async function offlineGet(path, mode = 'no-cors') {
    let answered = null;
    handlers.fetch({
        request: { url: ORIGIN + path, method: 'GET', mode },
        respondWith: (p) => { answered = p; },
    });
    if (!answered) return null;
    try { return await answered; } catch (_) { return null; }
}

await fire('install');
assert.ok(cacheApi._store.size === 1, 'install must fill exactly the current cache');
const [cacheName] = await cacheApi.keys();
assert.match(cacheName, /^evershelf-v\d+\.\d+\.\d+[a-z]+$/,
    'the cache name carries the version and the stamp letter: a style-only release must still invalidate');

// A stamped script and a stamped stylesheet resolve to what the shell precached.
for (const path of ['assets/js/app.js?v=20270103a', 'assets/css/style.css?v=20270103a',
    'assets/js/core/local_notify.js?v=20270103a', 'assets/img/logo/logo.png']) {
    const res = await offlineGet(BASE + path);
    assert.ok(res, `${path} was not answered offline — the boot would come out blank`);
    assert.equal(res.body, 'precache:' + ORIGIN + BASE + path.split('?')[0],
        `${path} must be served from the file the CURRENT cache precached`);
}

// The navigation itself (no trail after it) still lands on the cached index.html.
{
    const res = await offlineGet(BASE, 'navigate');
    assert.ok(res && res.body === 'precache:' + ORIGIN + BASE, 'the app root must answer offline');
    const deep = await offlineGet(BASE + 'index.html', 'navigate');
    assert.ok(deep, 'index.html must answer offline');
}

// A file nobody precached is still a miss — the fix must not invent answers.
assert.equal(await offlineGet(BASE + 'assets/js/not-a-file.js?v=20270103a'), null,
    'an uncached asset must still fail instead of being faked');

console.log('check-sw-shell: OK (' + shell.length + ' files precached)');
