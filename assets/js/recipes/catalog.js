/**
 * EverShelf — Phase 4: Modular Mealie Recipe Catalog UI.
 *
 * Concurrency & UX guarantees:
 *   - Debounced search (250 ms) with AbortController + monotonic requestSeq
 *     so fast typing or tab switches never render stale responses.
 *   - Lazy-loaded tiny WebP thumbnails in Grid mode, plus a Compact List mode
 *     (zero image requests while browsing; image loads on recipe click).
 *   - Sync button locks while in-flight to prevent double-submit.
 *   - Native Back / CloseWatcher integration via `_OVERLAY_CLOSERS`.
 */
(function (root) {
    'use strict';

    const state = {
        open: false,
        q: '',
        // The whole library first, sorted by best match: opening on "cookable" showed an
        // empty list for every pantry that could not cover a whole dish («mancano le ricette»).
        // The chips above the list count the cookable / one-away / two-away states.
        coverage: 'all',
        expiringFirst: false,
        maxTime: 0,
        category: '',
        tags: [],
        sort: 'missing',
        facets: { categories: [], tags: [] },
        facetsLoaded: false,
        facetsDrawerOpen: false,
        facetsFilterQ: '',
        viewMode: 'grid',
        page: 1,
        perPage: 24,
        total: 0,
        counts: { cookable: 0, one_away: 0, two_away: 0, with_alts: 0, all: 0 },
        recipes: [],
        durationMs: 0,
        loading: false,
        syncing: false,
        seq: 0,
        abort: null,
        barcodeSeq: 0,
        barcodeAbort: null,
        autoSyncTried: false,
        syncedAt: 0,
        scanStream: null,
        scanRaf: 0,
        imgAbort: null,
        blobUrls: new Map(),
        imgObserver: null,
        debounceTimer: null,
        respCache: new Map(),
    };

    const CACHE_TTL_MS = 45000;
    const CACHE_MAX = 30;

    function clearRespCache() {
        state.respCache.clear();
    }

    function esc(s) {
        return typeof root.escapeHtml === 'function'
            ? root.escapeHtml(String(s == null ? '' : s))
            : String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    function imageUrl(id, size, token) {
        const base = typeof root.API_BASE === 'string' ? root.API_BASE : 'api/index.php';
        const thumbBase = base.replace(/index\.php(\?.*)?$/i, 'mealie_thumb.php');
        const qs = `id=${encodeURIComponent(id)}&size=${encodeURIComponent(size)}&v=${encodeURIComponent(token || '')}`;
        return `${thumbBase}?${qs}`;
    }

    function revokeBlobUrls() {
        if (state.imgAbort) {
            state.imgAbort.abort();
            state.imgAbort = null;
        }
        if (state.imgObserver) {
            state.imgObserver.disconnect();
            state.imgObserver = null;
        }
        for (const u of state.blobUrls.values()) {
            try { URL.revokeObjectURL(u); } catch (_) {}
        }
        state.blobUrls.clear();
    }

    async function hydrateThumb(imgEl) {
        const url = imgEl && imgEl.dataset ? imgEl.dataset.authSrc : '';
        if (!url || imgEl.dataset.loaded) return;
        imgEl.dataset.loaded = '1';
        if (state.blobUrls.has(url)) {
            imgEl.src = state.blobUrls.get(url);
            return;
        }
        try {
            const headers = typeof root.apiAuthHeaders === 'function' ? root.apiAuthHeaders() : {};
            const signal = state.imgAbort ? state.imgAbort.signal : undefined;
            const resp = await fetch(url, { headers, signal });
            const ct = (resp.headers && resp.headers.get('content-type')) || '';
            if (!resp.ok || !ct.startsWith('image/')) { imgEl.remove(); return; }
            const blob = await resp.blob();
            if (!state.open) return;
            const objUrl = URL.createObjectURL(blob);
            state.blobUrls.set(url, objUrl);
            imgEl.src = objUrl;
        } catch (_) {
            if (imgEl.isConnected && !imgEl.src) imgEl.remove();
        }
    }

    function observeThumbs(container) {
        if (!container) return;
        if (state.imgObserver) state.imgObserver.disconnect();
        if (state.imgAbort) state.imgAbort.abort();
        state.imgAbort = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const imgs = Array.from(container.querySelectorAll('img[data-auth-src]'));
        if (!imgs.length) return;
        if (typeof IntersectionObserver !== 'undefined') {
            state.imgObserver = new IntersectionObserver((entries, obs) => {
                for (const entry of entries) {
                    if (entry.isIntersecting) {
                        obs.unobserve(entry.target);
                        hydrateThumb(entry.target);
                    }
                }
            }, { rootMargin: '120px' });
            imgs.forEach(img => state.imgObserver.observe(img));
        } else {
            imgs.forEach(hydrateThumb);
        }
    }

    function stopBarcodeScan(fromHistory) {
        if (!fromHistory && typeof history !== 'undefined' && history.state && history.state.rcView === 'scan') {
            history.back();
            return;
        }
        if (state.scanRaf) {
            clearTimeout(state.scanRaf);
            state.scanRaf = 0;
        }
        if (state.scanSched) {
            state.scanSched.stop();
            state.scanSched = null;
        }
        if (state.scanStream) {
            try { state.scanStream.getTracks().forEach(t => t.stop()); } catch (_) {}
            state.scanStream = null;
        }
        const ov = document.getElementById('rc-barcode-scan');
        if (ov) ov.remove();
    }

    function extractRecipeSearchTerm(product) {
        if (!product) return '';
        const shop = String(product.shopping_name || '').trim();
        if (shop && shop.length >= 3) return shop;
        const rawName = String(product.name || '').replace(/\([^)]*\)/g, ' ').trim();
        if (typeof root.vocabNounHead === 'function' && rawName) {
            const head = String(root.vocabNounHead(rawName) || '').trim();
            if (head && head.length >= 3) return head;
        }
        return rawName;
    }

    async function lookupBarcodeForSearch(digits) {
        if (state.barcodeAbort) state.barcodeAbort.abort();
        state.barcodeAbort = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const mySeq = ++state.barcodeSeq;
        if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_lookup_barcode', { code: digits }), 'info');

        try {
            const opts = state.barcodeAbort ? { signal: state.barcodeAbort.signal } : {};
            const res = await root.api('resolve_barcode', { barcode: digits }, 'GET', null, opts, 15000);
            if (mySeq !== state.barcodeSeq || !state.open) return;
            const prod = (res && res.product) ? res.product : (res && res.local_product ? res.local_product : null);
            const term = extractRecipeSearchTerm(prod);
            if (!term) {
                if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_barcode_not_found', { code: digits }), 'info');
                return;
            }
            state.q = term;
            state.page = 1;
            const inp = document.getElementById('rc-catalog-search');
            if (inp) inp.value = term;
            if (typeof root.showToast === 'function') {
                root.showToast(root.t('recipes.rc_barcode_search', { name: prod.name || term, term }), 'success');
            }
            fetchCatalog();
        } catch (err) {
            if (mySeq !== state.barcodeSeq || !state.open) return;
            if (err && err.name === 'AbortError') return;
            if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_barcode_failed'), 'error');
        }
    }

    async function startBarcodeScan() {
        stopBarcodeScan(true);
        const Detector = typeof root.BarcodeDetector === 'function' ? root.BarcodeDetector : null;
        if (!Detector || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            if (typeof root.showToast === 'function') {
                root.showToast(root.t('recipes.rc_scan_unavailable'), 'info');
            }
            return;
        }

        const ov = document.createElement('div');
        ov.id = 'rc-barcode-scan';
        ov.className = 'rc-detail-backdrop';
        ov.innerHTML = `
            <div class="rc-detail-card" style="max-width:420px;overflow:hidden;">
                <div class="rc-topbar">
                    <strong style="font-size:0.9rem;">${esc(root.t('recipes.rc_scan_title'))}</strong>
                    <button type="button" class="recipe-filter-chip" onclick="window._rcCatalogStopScan()">${esc(root.t('btn.cancel'))}</button>
                </div>
                <div style="position:relative;background:#000;aspect-ratio:4/3;display:flex;align-items:center;justify-content:center;">
                    <video id="rc-scan-video" autoplay playsinline muted style="width:100%;height:100%;object-fit:cover;"></video>
                </div>
                <p class="settings-hint" style="text-align:center;padding:10px;margin:0;">${esc(root.t('recipes.rc_scan_hint'))}</p>
            </div>`;
        ov.onclick = (e) => { if (e.target === ov) stopBarcodeScan(); };
        document.body.appendChild(ov);
        try {
            if (typeof history !== 'undefined' && (!history.state || history.state.rcView !== 'scan')) {
                history.pushState({ rcView: 'scan' }, '');
            }
        } catch (_) {}

        try {
            const prof = typeof root.resolveScanPowerProfile === 'function'
                ? root.resolveScanPowerProfile({ isMobile: typeof window !== 'undefined' && window.innerWidth < 900 })
                : null;
            const candidates = (prof && typeof root.buildCameraConstraintFallbacks === 'function')
                ? root.buildCameraConstraintFallbacks(prof, { facingMode: { ideal: 'environment' } })
                : [{ video: { width: { ideal: 1280 }, height: { ideal: 720 }, frameRate: { ideal: 15 }, facingMode: { ideal: 'environment' } } }, { video: { facingMode: { ideal: 'environment' } } }];
            let stream = null;
            let lastErr = null;
            for (const c of candidates) {
                try {
                    stream = await navigator.mediaDevices.getUserMedia({ ...c, audio: false });
                    break;
                } catch (e) {
                    lastErr = e;
                    if (e && e.name !== 'OverconstrainedError') throw e;
                }
            }
            if (!stream) throw (lastErr || new Error('camera_unavailable'));
            if (!document.getElementById('rc-barcode-scan')) {
                stream.getTracks().forEach(t => t.stop());
                return;
            }
            state.scanStream = stream;
            const video = document.getElementById('rc-scan-video');
            if (video) {
                video.srcObject = stream;
                await video.play().catch(() => {});
            }
            const detector = new Detector({ formats: ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128'] });
            const runDetect = async () => {
                if (!state.scanStream || !video || !document.getElementById('rc-barcode-scan')) return false;
                if (typeof document !== 'undefined' && document.hidden) return true;
                try {
                    if (video.readyState >= 2) {
                        const codes = await detector.detect(video);
                        const hit = codes && codes.find(c => /^\d{8,14}$/.test(String(c.rawValue || '').trim()));
                        if (hit) {
                            const digits = String(hit.rawValue).trim();
                            stopBarcodeScan();
                            lookupBarcodeForSearch(digits);
                            return false;
                        }
                    }
                } catch (_) {}
                return true;
            };
            if (prof && typeof root.createScanScheduler === 'function') {
                state.scanSched = root.createScanScheduler(prof, {
                    onTick: runDetect,
                    onIdleSleep: () => stopBarcodeScan(),
                });
                state.scanSched.start();
            } else {
                const tick = async () => {
                    const keep = await runDetect();
                    if (keep) state.scanRaf = setTimeout(tick, 150);
                };
                state.scanRaf = setTimeout(tick, 150);
            }
        } catch (_) {
            stopBarcodeScan();
            if (typeof root.showToast === 'function') {
                root.showToast(root.t('recipes.rc_scan_denied'), 'info');
            }
        }
    }

    function closeMealieCatalog(fromHistory) {
        if (!fromHistory && typeof history !== 'undefined' && history.state && history.state.rcView === 'catalog') {
            history.back();
            return;
        }
        stopBarcodeScan(true);
        if (state.barcodeAbort) {
            state.barcodeAbort.abort();
            state.barcodeAbort = null;
        }
        if (state.abort) {
            state.abort.abort();
            state.abort = null;
        }
        revokeBlobUrls();
        clearTimeout(state.debounceTimer);
        state.open = false;
        state.facetsLoaded = false;
        clearRespCache();
        const el = document.getElementById('rc-catalog-overlay');
        if (el) el.remove();
    }

    async function fetchCatalog() {
        if (!state.open) return;
        if (state.abort) state.abort.abort();
        state.abort = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const mySeq = ++state.seq;
        state.loading = true;
        renderBody();

        const params = {
            q: state.q,
            filter: state.coverage || 'cookable',
            expiring_first: state.expiringFirst ? 1 : 0,
            max_time: state.maxTime || 0,
            category: state.category || '',
            tags: Array.isArray(state.tags) ? state.tags.join(',') : '',
            sort: state.sort || 'missing',
            include_facets: state.facetsLoaded ? 0 : 1,
            page: state.page,
            per_page: state.perPage,
        };

        const cacheKey = JSON.stringify({
            q: params.q,
            filter: params.filter,
            expiring_first: params.expiring_first,
            max_time: params.max_time,
            category: params.category,
            tags: params.tags,
            sort: params.sort,
            page: params.page,
            per_page: params.per_page,
        });
        const cached = state.facetsLoaded ? state.respCache.get(cacheKey) : null;
        if (cached && (Date.now() - cached.at) < CACHE_TTL_MS) {
            state.loading = false;
            state.recipes = cached.recipes;
            state.total = cached.total;
            state.counts = cached.counts;
            state.durationMs = 0;
            renderShell();
            return;
        }

        try {
            const opts = state.abort ? { signal: state.abort.signal } : {};
            const res = await root.api('mealie_catalog', params, 'GET', null, opts, 25000);
            if (mySeq !== state.seq || !state.open) return;
            state.loading = false;
            if (res && res.success) {
                state.recipes = Array.isArray(res.recipes) ? res.recipes : [];
                state.total = Number(res.total || 0);
                state.counts = res.counts || state.counts;
                if (res.facets && typeof res.facets === 'object') {
                    state.facets = {
                        categories: Array.isArray(res.facets.categories) ? res.facets.categories : [],
                        tags: Array.isArray(res.facets.tags) ? res.facets.tags : [],
                    };
                    state.facetsLoaded = true;
                }
                state.durationMs = Number(res.duration_ms || 0);
                state.syncedAt = Number(res.synced_at || 0);
                if (state.respCache.size >= CACHE_MAX) {
                    const firstKey = state.respCache.keys().next().value;
                    if (firstKey !== undefined) state.respCache.delete(firstKey);
                }
                state.respCache.set(cacheKey, {
                    at: Date.now(),
                    recipes: state.recipes,
                    total: state.total,
                    counts: state.counts,
                });
            } else {
                state.recipes = [];
                state.total = 0;
            }
            renderShell();
            autoSyncCatalogIfStale();
        } catch (err) {
            if (mySeq !== state.seq || !state.open) return;
            if (err && err.name === 'AbortError') return;
            state.loading = false;
            state.recipes = [];
            renderBody();
        }
    }

    /**
     * A catalog index older than 6 h asks Mealie once per session and repaints when new
     * recipes arrived (the sync is incremental: one paginated list, details only for the
     * changed slugs). Silent: the household did not press anything.
     */
    function autoSyncCatalogIfStale() {
        if (state.autoSyncTried) return;
        const age = (Date.now() / 1000) - (Number(state.syncedAt) || 0);
        if (age < 6 * 3600) return;
        state.autoSyncTried = true;
        root.api('mealie_sync', {}, 'POST', {}, {}, 120000).then((res) => {
            if (!res || !res.success) return;
            if (res.added || res.updated || res.deleted) {
                state.facetsLoaded = false;
                clearRespCache();
                if (state.open) fetchCatalog();
            }
        }).catch(() => {});
    }

    function scheduleSearch(val) {
        const trimmed = String(val || '').trim();
        state.q = trimmed;
        state.page = 1;
        clearTimeout(state.debounceTimer);
        if (/^\d{8,14}$/.test(trimmed)) {
            state.debounceTimer = setTimeout(() => lookupBarcodeForSearch(trimmed), 200);
            return;
        }
        if (state.barcodeAbort) {
            state.barcodeAbort.abort();
            state.barcodeAbort = null;
        }
        state.debounceTimer = setTimeout(fetchCatalog, 250);
    }

    function setFilter(patch) {
        Object.assign(state, patch);
        if (!('page' in patch)) state.page = 1;
        const body = document.querySelector('#rc-catalog-overlay .rc-body');
        if (body) body.scrollTop = 0;
        fetchCatalog();
    }

    async function syncMealie(btn) {
        if (state.syncing) return;
        state.syncing = true;
        if (btn) { btn.disabled = true; btn.textContent = '↻ …'; }
        try {
            const res = await root.api('mealie_sync', {}, 'POST', {}, {}, 120000);
            if (typeof root.showToast === 'function') {
                const msg = res && res.already_running
                    ? root.t('recipes.mealie_sync_running')
                    : (res && res.success
                        ? root.t('recipes.rc_sync_done', { added: res.added || 0, updated: res.updated || 0 })
                        : root.t('recipes.rc_sync_failed'));
                root.showToast(msg, res && res.success ? 'success' : 'error');
            }
            if (res && res.success) {
                state.facetsLoaded = false;
                clearRespCache();
                fetchCatalog();
            }
        } catch (e) {
            if (typeof root.showToast === 'function') root.showToast(root.t('error.connection'), 'error');
        } finally {
            state.syncing = false;
            if (btn) { btn.disabled = false; btn.textContent = '↻ ' + root.t('recipes.sync'); }
        }
    }

    function badgeHtml(r) {
        // Mealie's default template (one placeholder step + «1 Cup Flour») is not a dish.
        if (r.placeholder) {
            return `<span class="rc-badge rc-badge-miss">${esc(root.t('recipes.rc_placeholder_badge'))}</span>`;
        }
        if (r.missing_count === 0) {
            return `<span class="rc-badge rc-badge-ready">✓ ${r.matched}/${r.total}</span>`;
        }
        if (r.possible_alts > 0 && r.missing_count <= r.possible_alts) {
            return `<span class="rc-badge rc-badge-alt">💡 ${esc(root.t('recipes.rc_possible_alts', { n: r.possible_alts }))}</span>`;
        }
        const preview = (r.missing_preview && r.missing_preview[0]) ? String(r.missing_preview[0]) : '';
        const label = r.missing_count === 1
            ? (preview ? root.t('recipes.rc_missing_one_name', { name: preview }) : root.t('recipes.one_away'))
            : root.t('recipes.rc_missing_many', { n: r.missing_count });
        return `<span class="rc-badge rc-badge-miss">${esc(label)}</span>`;
    }

    function renderBody() {
        const listEl = document.getElementById('rc-catalog-list');
        const pagerEl = document.getElementById('rc-catalog-pager');
        const metaEl = document.getElementById('rc-catalog-meta');
        if (!listEl) return;

        if (metaEl) {
            const countTxt = state.total === 1
                ? root.t('recipes.rc_count_one')
                : root.t('recipes.rc_count_many', { n: state.total });
            metaEl.textContent = state.loading ? '…' : `${countTxt} · ${state.durationMs} ms`;
        }

        if (state.loading && !state.recipes.length) {
            listEl.innerHTML = `<p class="settings-hint" style="text-align:center;padding:24px;">${esc(root.t('recipes.rc_loading'))}</p>`;
            if (pagerEl) pagerEl.innerHTML = '';
            return;
        }

        if (!state.recipes.length) {
            const c = state.counts || {};
            const hasMoreInFilter = state.coverage !== 'all' && (c.all || 0) > 0;
            const hasActiveFilter = !!(state.category || (state.tags && state.tags.length) || state.q || state.maxTime || state.expiringFirst);
            const actions = [];
            if (hasMoreInFilter) {
                if ((c.with_alts || 0) > 0 && state.coverage !== 'with_alts') {
                    actions.push(`<button type="button" class="recipe-filter-chip is-active" onclick="window._rcCatalogFilter({coverage:'with_alts'})">${esc(root.t('recipes.with_alts'))} (${c.with_alts})</button>`);
                }
                if ((c.one_away || 0) > 0 && state.coverage !== 'one_away') {
                    actions.push(`<button type="button" class="recipe-filter-chip" onclick="window._rcCatalogFilter({coverage:'one_away'})">${esc(root.t('recipes.one_away'))} (${c.one_away})</button>`);
                }
                if ((c.two_away || 0) > 0 && state.coverage !== 'two_away') {
                    actions.push(`<button type="button" class="recipe-filter-chip" onclick="window._rcCatalogFilter({coverage:'two_away'})">${esc(root.t('recipes.two_away'))} (${c.two_away})</button>`);
                }
                actions.push(`<button type="button" class="recipe-filter-chip" onclick="window._rcCatalogFilter({coverage:'all'})">📚 ${esc(root.t('recipes.show_all_matching'))} (${c.all})</button>`);
            }
            if (hasActiveFilter) {
                actions.push(`<button type="button" class="recipe-filter-chip" onclick="window._rcCatalogClearFilters()">✕ ${esc(root.t('recipes.clear_filters'))}</button>`);
            }
            const emptyLibrary = ((c.all || 0) === 0) && !hasActiveFilter;
            const msg = emptyLibrary
                ? root.t('recipes.mealie_empty')
                : (hasMoreInFilter ? root.t('recipes.none_cookable_hint') : root.t('recipes.rc_no_match'));
            listEl.innerHTML = `
                <div style="text-align:center;padding:28px 12px;display:flex;flex-direction:column;align-items:center;gap:10px;">
                    <p class="settings-hint" style="margin:0;">${esc(msg)}</p>
                    ${actions.length ? `<div style="display:flex;flex-wrap:wrap;justify-content:center;gap:6px;">${actions.join('')}</div>` : ''}
                </div>`;
            if (pagerEl) pagerEl.innerHTML = '';
            return;
        }

        if (state.viewMode === 'compact') {
            listEl.innerHTML = `<div class="rc-list">${state.recipes.map(r => `
                <button type="button" class="rc-list-row" data-rc-slug="${esc(r.slug)}">
                    <div style="min-width:0;flex:1 1 auto;">
                        <div class="rc-card-title" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(r.title)}</div>
                        <div class="rc-card-meta">${r.total_minutes ? `⏱️ ${r.total_minutes}m · ` : ''}🍽️ ${r.servings}${r.expiring_hits ? ' · ' + esc(root.t('recipes.expiring')) : ''}</div>
                    </div>
                    ${badgeHtml(r)}
                </button>`).join('')}</div>`;
        } else {
            listEl.innerHTML = `<div class="rc-grid">${state.recipes.map(r => `
                <button type="button" class="rc-card" data-rc-slug="${esc(r.slug)}">
                    <div class="rc-thumb">
                        ${r.has_image
                            ? `<img data-auth-src="${esc(imageUrl(r.mealie_id, 'tiny', r.image_token))}" alt="" decoding="async">`
                            : '<span class="rc-thumb-fallback">🍳</span>'}
                        ${badgeHtml(r)}
                    </div>
                    <div class="rc-card-body">
                        <div class="rc-card-title">${esc(r.title)}</div>
                        <div class="rc-card-meta">${r.total_minutes ? `⏱️ ${r.total_minutes} min · ` : ''}🍽️ ${r.servings}${r.expiring_hits ? ' · ' + esc(root.t('recipes.expiring')) : ''}</div>
                    </div>
                </button>`).join('')}</div>`;
            observeThumbs(listEl);
        }

        if (pagerEl) {
            const totalPages = Math.max(1, Math.ceil(state.total / state.perPage));
            pagerEl.innerHTML = `
                <span>${esc(root.t('recipes.rc_page', { page: state.page, total: totalPages }))}</span>
                <div style="display:flex;gap:6px;">
                    <button type="button" class="recipe-filter-chip" ${state.page <= 1 ? 'disabled' : ''} onclick="window._rcCatalogPage(-1)">${esc(root.t('recipes.rc_prev'))}</button>
                    <button type="button" class="recipe-filter-chip" ${state.page >= totalPages ? 'disabled' : ''} onclick="window._rcCatalogPage(1)">${esc(root.t('recipes.rc_next'))}</button>
                </div>`;
        }
    }

    // Generic heuristic to demote scraper/housekeeping tags (e.g. "Nutrition estimated",
    // "Needs review", "Draft", numeric scale tags like "Sweetness 1" / "Tier 2", "_internal")
    // below culinary tags without hiding them — works across any Mealie library.
    function isHousekeepingTag(name) {
        const s = String(name || '').trim();
        if (!s) return true;
        if (/^[_#.]/.test(s)) return true;
        if (/\b(estimated|rough|unverified|todo|wip|draft|imported|needs[\s_-]*review|auto[\s_-]*tag|sync)\b/i.test(s)) return true;
        if (/\s+\d+$/.test(s)) return true;
        return false;
    }

    function renderFacetsBar() {
        const wrap = document.getElementById('rc-catalog-facets');
        if (!wrap) return;
        const cats = (state.facets && state.facets.categories) ? state.facets.categories : [];
        const rawTags = (state.facets && state.facets.tags) ? state.facets.tags : [];
        // Keep culinary/descriptive tags ahead of housekeeping tags while preserving count order within each group
        const orderedTags = [
            ...rawTags.filter(t => !isHousekeepingTag(t.name)),
            ...rawTags.filter(t => isHousekeepingTag(t.name)),
        ];
        const catItems = cats.map(c => ({ kind: 'category', name: c.name, count: c.count }));
        const tagItems = orderedTags.map(t => ({ kind: 'tag', name: t.name, count: t.count }));
        const combined = [...catItems, ...tagItems];
        const activeTagsLower = new Set((state.tags || []).map(t => String(t).toLowerCase()));
        if (!combined.length && !state.category && !activeTagsLower.size) {
            wrap.innerHTML = '';
            return;
        }
        const isActive = (item) => (item.kind === 'category' && state.category && state.category.toLowerCase() === item.name.toLowerCase())
            || (item.kind === 'tag' && activeTagsLower.has(item.name.toLowerCase()));

        // Balanced quick strip: pin active pills first, then mix up to 6 categories + 8 tags
        // so neither categories nor tags starve the other (unused slots roll over automatically).
        const MAX_QUICK = 14;
        const activeItems = combined.filter(isActive);
        const remCats = catItems.filter(it => !isActive(it));
        const remTags = tagItems.filter(it => !isActive(it));
        const slotsLeft = Math.max(0, MAX_QUICK - activeItems.length);
        const catTarget = Math.min(remCats.length, Math.max(6, slotsLeft - remTags.length));
        const tagTarget = Math.min(remTags.length, Math.max(0, slotsLeft - catTarget));
        const quickPills = [
            ...activeItems,
            ...remCats.slice(0, catTarget),
            ...remTags.slice(0, tagTarget),
        ].slice(0, MAX_QUICK);
        const hasMore = combined.length > quickPills.length;
        const hasAnyFilter = !!(state.category || activeTagsLower.size || state.q || state.maxTime || state.expiringFirst);

        const pillHtml = (it) => {
            const active = isActive(it);
            const icon = it.kind === 'category' ? '📂' : '🏷️';
            return `<button type="button" class="recipe-filter-chip ${active ? 'is-active' : ''}" data-rc-facet-kind="${it.kind}" data-rc-facet-val="${esc(it.name)}">${icon} ${esc(it.name)} <span style="opacity:0.7;font-size:0.7rem;">(${it.count})</span></button>`;
        };

        const renderDrawerPillsHtml = () => {
            const fq = state.facetsFilterQ.trim().toLowerCase();
            const matching = fq ? combined.filter(it => it.name.toLowerCase().includes(fq)) : combined;
            const MAX_VISIBLE = 48;
            const visible = matching.slice(0, MAX_VISIBLE);
            const extraCount = matching.length - visible.length;
            return `${visible.length ? visible.map(pillHtml).join('') : `<span class="settings-hint">${esc(root.t('recipes.no_tags_match'))}</span>`}`
                + (extraCount > 0 ? `<span class="settings-hint" style="width:100%;margin-top:2px;">${esc(root.t('recipes.rc_more_tags', { n: extraCount }))}</span>` : '');
        };

        // Keep "All tags" button pinned on the LEFT so mobile users never have to scroll past 14 pills to find it
        const existingSearch = document.getElementById('rc-facets-search');
        const existingPills = document.getElementById('rc-facets-drawer-pills');
        if (state.facetsDrawerOpen && existingSearch && existingPills) {
            existingPills.innerHTML = renderDrawerPillsHtml();
            return;
        }

        const drawerHtml = state.facetsDrawerOpen ? `
            <div class="rc-facets-drawer">
                <input type="search" class="rc-facets-drawer-search" id="rc-facets-search"
                    value="${esc(state.facetsFilterQ)}"
                    placeholder="${esc(root.t('recipes.filter_tags'))}"
                    oninput="window._rcCatalogFacetSearch(this.value)" />
                <div id="rc-facets-drawer-pills" style="display:flex;flex-wrap:wrap;gap:6px;width:100%;">${renderDrawerPillsHtml()}</div>
            </div>` : '';

        wrap.innerHTML = `
            <div class="rc-facets-row">
                ${hasMore ? `<button type="button" class="recipe-filter-chip ${state.facetsDrawerOpen ? 'is-active' : ''}" onclick="window._rcCatalogToggleFacets()">🏷️ ${state.facetsDrawerOpen ? esc(root.t('recipes.less_tags')) : `${esc(root.t('recipes.all_tags'))} (${combined.length})`}</button>` : ''}
                ${hasAnyFilter ? `<button type="button" class="recipe-filter-chip" onclick="window._rcCatalogClearFilters()">✕ ${esc(root.t('recipes.clear_filters'))}</button>` : ''}
                ${quickPills.map(pillHtml).join('')}
            </div>
            ${drawerHtml}`;
    }

    function renderShell() {
        const chipsEl = document.getElementById('rc-catalog-chips');
        if (chipsEl) {
            const c = state.counts;
            chipsEl.innerHTML = `
                <button type="button" class="recipe-filter-chip ${state.coverage === 'cookable' ? 'is-active' : ''}" onclick="window._rcCatalogFilter({coverage:'cookable'})">${esc(root.t('recipes.cookable'))} (${c.cookable || 0})</button>
                <button type="button" class="recipe-filter-chip ${state.coverage === 'with_alts' ? 'is-active' : ''}" onclick="window._rcCatalogFilter({coverage:'with_alts'})">${esc(root.t('recipes.with_alts'))} (${c.with_alts || 0})</button>
                <button type="button" class="recipe-filter-chip ${state.coverage === 'one_away' ? 'is-active' : ''}" onclick="window._rcCatalogFilter({coverage:'one_away'})">${esc(root.t('recipes.one_away'))} (${c.one_away || 0})</button>
                <button type="button" class="recipe-filter-chip ${state.coverage === 'two_away' ? 'is-active' : ''}" onclick="window._rcCatalogFilter({coverage:'two_away'})">${esc(root.t('recipes.two_away'))} (${c.two_away || 0})</button>
                <button type="button" class="recipe-filter-chip ${state.coverage === 'all' ? 'is-active' : ''}" onclick="window._rcCatalogFilter({coverage:'all'})">${esc(root.t('recipes.all'))} (${c.all || 0})</button>
                <button type="button" class="recipe-filter-chip ${state.expiringFirst ? 'is-active' : ''}" onclick="window._rcCatalogFilter({expiringFirst:!window._rcState.expiringFirst})">${esc(root.t('recipes.expiring'))}</button>
                <button type="button" class="recipe-filter-chip ${state.maxTime === 30 ? 'is-active' : ''}" onclick="window._rcCatalogFilter({maxTime:window._rcState.maxTime===30?0:30})">${esc(root.t('recipes.quick_30m'))}</button>
            `;
        }
        renderFacetsBar();
        const sortEl = document.getElementById('rc-sort-select');
        if (sortEl) sortEl.value = state.sort || 'missing';
        const gBtn = document.getElementById('rc-view-grid');
        const lBtn = document.getElementById('rc-view-compact');
        if (gBtn) gBtn.classList.toggle('is-active', state.viewMode === 'grid');
        if (lBtn) lBtn.classList.toggle('is-active', state.viewMode === 'compact');
        renderBody();
    }

    function openMealieCatalog(fromHistory) {
        if (document.getElementById('rc-catalog-overlay')) return;
        state.open = true;
        if (!fromHistory) {
            try {
                if (typeof history !== 'undefined' && (!history.state || history.state.rcView !== 'catalog')) {
                    history.pushState({ rcView: 'catalog' }, '');
                }
            } catch (_) {}
        }
        const el = document.createElement('div');
        el.id = 'rc-catalog-overlay';
        el.className = 'rc-overlay';
        el.setAttribute('role', 'dialog');
        el.setAttribute('aria-modal', 'true');
        el.innerHTML = `
            <div class="rc-topbar">
                <button type="button" class="recipe-filter-chip" onclick="closeMealieCatalog()">${esc(root.t('btn.back'))}</button>
                <h3 class="rc-topbar-title">📚 ${esc(root.t('recipes.mealie_title'))}</h3>
                <button type="button" class="recipe-filter-chip" onclick="window._rcCatalogSync(this)">↻ ${esc(root.t('recipes.sync'))}</button>
            </div>
            <div class="rc-body">
                <p class="settings-hint rc-intro">${esc(root.t('recipes.rc_catalog_intro'))}</p>
                <div class="rc-search-wrap" style="display:flex;gap:6px;align-items:center;">
                    <input type="search" class="rc-search" id="rc-catalog-search"
                        value="${esc(state.q)}"
                        placeholder="${esc(root.t('recipes.search_placeholder'))}"
                        oninput="window._rcCatalogSearch(this.value)" />
                    <button type="button" class="recipe-filter-chip" onclick="window._rcCatalogStartScan()" title="${esc(root.t('recipes.scan_barcode'))}" style="padding:10px 12px;">📷</button>
                </div>
                <div class="rc-chips" id="rc-catalog-chips"></div>
                <div class="rc-facets-wrap" id="rc-catalog-facets"></div>
                <div class="rc-util">
                    <span id="rc-catalog-meta"></span>
                    <div class="rc-util-right">
                        <select id="rc-sort-select" class="rc-sort-select" aria-label="${esc(root.t('recipes.sort_aria'))}" onchange="window._rcCatalogFilter({sort:this.value})">
                            <option value="missing">${esc(root.t('recipes.sort_match'))}</option>
                            <option value="time">${esc(root.t('recipes.sort_time'))}</option>
                            <option value="expiring">${esc(root.t('recipes.sort_expiring'))}</option>
                            <option value="title">${esc(root.t('recipes.sort_az'))}</option>
                        </select>
                        <button type="button" class="recipe-filter-chip" onclick="window._rcCatalogSurprise()" title="${esc(root.t('recipes.surprise_me'))}">🎲</button>
                        <div class="rc-view-toggle">
                            <button type="button" id="rc-view-grid" class="rc-view-btn is-active" onclick="window._rcCatalogView('grid')">▦ ${esc(root.t('recipes.view_photos'))}</button>
                            <button type="button" id="rc-view-compact" class="rc-view-btn" onclick="window._rcCatalogView('compact')">☰ ${esc(root.t('recipes.view_list'))}</button>
                        </div>
                    </div>
                </div>
                <div id="rc-catalog-list"></div>
                <div class="rc-pager" id="rc-catalog-pager"></div>
            </div>`;
        document.body.appendChild(el);
        // Delegated click handler avoids inline JS string quoting issues with apostrophes
        el.addEventListener('click', (e) => {
            const facetBtn = e.target && e.target.closest ? e.target.closest('[data-rc-facet-kind]') : null;
            if (facetBtn) {
                const kind = facetBtn.dataset.rcFacetKind;
                const val = facetBtn.dataset.rcFacetVal || '';
                if (kind === 'category') {
                    const next = state.category.toLowerCase() === val.toLowerCase() ? '' : val;
                    state.facetsDrawerOpen = false;
                    setFilter({ category: next });
                } else if (kind === 'tag') {
                    const cur = Array.isArray(state.tags) ? state.tags.slice() : [];
                    const idx = cur.findIndex(t => t.toLowerCase() === val.toLowerCase());
                    if (idx >= 0) cur.splice(idx, 1);
                    else if (cur.length < 4) cur.push(val);
                    else cur[cur.length - 1] = val;
                    state.facetsDrawerOpen = false;
                    setFilter({ tags: cur });
                }
                return;
            }
            const cardBtn = e.target && e.target.closest ? e.target.closest('[data-rc-slug]') : null;
            if (cardBtn && typeof root.openMealieRecipeDetail === 'function') {
                root.openMealieRecipeDetail(cardBtn.dataset.rcSlug);
            }
        });
        // On narrow desktop windows where filter strips still overflow, map vertical mouse wheel to horizontal scroll
        el.addEventListener('wheel', (e) => {
            const strip = e.target && e.target.closest ? e.target.closest('.rc-chips, .rc-facets-row') : null;
            if (!strip || strip.scrollWidth <= strip.clientWidth + 2) return;
            if (Math.abs(e.deltaY) > Math.abs(e.deltaX)) {
                strip.scrollLeft += e.deltaY;
                e.preventDefault();
            }
        }, { passive: false });
        renderShell();
        fetchCatalog();
    }

    if (typeof root._OVERLAY_CLOSERS === 'object' && root._OVERLAY_CLOSERS) {
        root._OVERLAY_CLOSERS['rc-catalog-overlay'] = closeMealieCatalog;
    }

    root._rcState = state;
    root._rcCatalogSearch = scheduleSearch;
    root._rcCatalogStartScan = startBarcodeScan;
    root._rcCatalogStopScan = stopBarcodeScan;
    root._rcCatalogFilter = setFilter;
    root._rcCatalogClearFilters = () => {
        const inp = document.getElementById('rc-catalog-search');
        if (inp) inp.value = '';
        state.facetsDrawerOpen = false;
        state.facetsFilterQ = '';
        setFilter({ q: '', category: '', tags: [], maxTime: 0, expiringFirst: false });
    };
    root._rcCatalogToggleFacets = () => {
        state.facetsDrawerOpen = !state.facetsDrawerOpen;
        if (!state.facetsDrawerOpen) state.facetsFilterQ = '';
        renderFacetsBar();
        if (state.facetsDrawerOpen) {
            const s = document.getElementById('rc-facets-search');
            if (s) s.focus();
        }
    };
    root._rcCatalogFacetSearch = (val) => {
        state.facetsFilterQ = String(val || '');
        renderFacetsBar();
    };
    root._rcCatalogSurprise = () => {
        if (!state.recipes.length) {
            if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_no_match'), 'info');
            return;
        }
        const pick = state.recipes[Math.floor(Math.random() * state.recipes.length)];
        if (pick && pick.slug && typeof root.openMealieRecipeDetail === 'function') {
            root.openMealieRecipeDetail(pick.slug);
        }
    };
    root._rcCatalogSync = syncMealie;
    root._rcCatalogInvalidate = () => { clearRespCache(); };
    root._rcCatalogView = (mode) => { state.viewMode = mode; renderShell(); };
    root._rcCatalogPage = (delta) => {
        state.page = Math.max(1, state.page + delta);
        const body = document.querySelector('#rc-catalog-overlay .rc-body');
        if (body) body.scrollTop = 0;
        fetchCatalog();
    };
    root.openMealieCatalog = openMealieCatalog;
    root.closeMealieCatalog = closeMealieCatalog;

    // Browser Back / Forward + Escape key navigation across Scanner -> Detail -> Catalog -> App
    if (typeof window !== 'undefined' && !window._rcNavBound) {
        window._rcNavBound = true;
        window.addEventListener('popstate', (e) => {
            const st = (e && e.state) || {};
            if (st.rcView === 'detail' && st.slug) {
                stopBarcodeScan(true);
                if (!state.open) openMealieCatalog(true);
                if (typeof root.openMealieRecipeDetail === 'function') {
                    root.openMealieRecipeDetail(st.slug, true);
                }
            } else if (st.rcView === 'catalog') {
                stopBarcodeScan(true);
                if (typeof root.closeMealieRecipeDetail === 'function') {
                    root.closeMealieRecipeDetail(true);
                }
                if (!state.open) openMealieCatalog(true);
            } else if (st.rcView !== 'scan') {
                stopBarcodeScan(true);
                if (typeof root.closeMealieRecipeDetail === 'function') {
                    root.closeMealieRecipeDetail(true);
                }
                if (state.open) closeMealieCatalog(true);
            }
        });
        document.addEventListener('keydown', (e) => {
            if (e.key !== 'Escape' && e.key !== 'Esc') return;
            if (document.getElementById('rc-barcode-scan')) {
                e.preventDefault();
                stopBarcodeScan();
                return;
            }
            if (document.getElementById('rc-detail-backdrop')) {
                e.preventDefault();
                if (typeof root.closeMealieRecipeDetail === 'function') {
                    root.closeMealieRecipeDetail();
                }
                return;
            }
            if (state.open) {
                e.preventDefault();
                if (state.facetsDrawerOpen) {
                    state.facetsDrawerOpen = false;
                    state.facetsFilterQ = '';
                    renderFacetsBar();
                } else {
                    closeMealieCatalog();
                }
            }
        });
    }
})(typeof globalThis !== 'undefined' ? globalThis : window);
