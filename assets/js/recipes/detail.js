/**
 * EverShelf — Phase 4 + 5: Recipe Detail & Full-Screen Cooking Mode.
 *
 * Features:
 *   - Auto full-screen (100dvh) on mobile (< 640px); toggleable two-column
 *     full-screen mode on desktop/tablet.
 *   - Screen Wake Lock toggle (navigator.wakeLock) released cleanly on close.
 *   - AbortController + monotonic requestSeq prevents stale detail renders.
 *   - Live servings scaler + tap-to-check cooking steps.
 *   - Phase 5 tiered missing items: Required, Possible Alternative (explicit
 *     human verification toggle), and Optional/Garnish, wired to shopping add.
 */
(function (root) {
    'use strict';

    const state = {
        open: false,
        recipe: null,
        servings: 4,
        fullScreen: false,
        wakeLock: null,
        checkedSteps: new Set(),
        confirmedAlts: new Set(),
        seq: 0,
        abort: null,
        heroBlobUrl: null,
        submitting: false,
    };

    function esc(s) {
        return typeof root.escapeHtml === 'function'
            ? root.escapeHtml(String(s == null ? '' : s))
            : String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    function imageUrl(id, token) {
        const base = typeof root.API_BASE === 'string' ? root.API_BASE : 'api/index.php';
        const sep = base.includes('?') ? '&' : '?';
        return `${base}${sep}action=mealie_image&id=${encodeURIComponent(id)}&size=full&v=${encodeURIComponent(token || '')}`;
    }

    async function releaseWakeLock() {
        if (state.wakeLock) {
            try { await state.wakeLock.release(); } catch (_) {}
            state.wakeLock = null;
        }
    }

    async function toggleWakeLock() {
        if (state.wakeLock) {
            await releaseWakeLock();
            render();
            return;
        }
        if (typeof navigator !== 'undefined' && navigator.wakeLock && navigator.wakeLock.request) {
            try {
                const lock = await navigator.wakeLock.request('screen');
                // Guard against close occurring while wakeLock.request() was pending
                if (!state.open) {
                    try { await lock.release(); } catch (_) {}
                    return;
                }
                state.wakeLock = lock;
                state.wakeLock.addEventListener('release', () => { state.wakeLock = null; render(); });
                if (typeof root.showToast === 'function') root.showToast('🔒 Screen will stay awake', 'info');
            } catch (_) {
                if (typeof root.showToast === 'function') root.showToast('Wake Lock unavailable on this device', 'info');
            }
        }
        render();
    }

    function revokeHeroBlob() {
        if (state.heroBlobUrl) {
            try { URL.revokeObjectURL(state.heroBlobUrl); } catch (_) {}
            state.heroBlobUrl = null;
        }
    }

    async function hydrateHeroImage(r, mySeq) {
        if (!r || !r.has_image) return;
        try {
            const headers = typeof root.apiAuthHeaders === 'function' ? root.apiAuthHeaders() : {};
            const signal = state.abort ? state.abort.signal : undefined;
            const resp = await fetch(imageUrl(r.mealie_id, r.image_token), { headers, signal });
            if (!resp.ok || mySeq !== state.seq || !state.open) return;
            const blob = await resp.blob();
            if (mySeq !== state.seq || !state.open) return;
            revokeHeroBlob();
            state.heroBlobUrl = URL.createObjectURL(blob);
            const img = document.getElementById('rc-detail-hero-img');
            if (img) {
                img.src = state.heroBlobUrl;
                img.style.display = 'block';
            }
        } catch (_) {}
    }

    function closeMealieRecipeDetail() {
        if (state.abort) {
            state.abort.abort();
            state.abort = null;
        }
        revokeHeroBlob();
        releaseWakeLock();
        state.open = false;
        state.recipe = null;
        const el = document.getElementById('rc-detail-backdrop');
        if (el) el.remove();
    }

    function scaleQty(rawQty, factor) {
        if (!rawQty) return '';
        const n = parseFloat(String(rawQty).replace(',', '.'));
        if (!Number.isFinite(n) || n <= 0) return String(rawQty);
        const scaled = Math.round(n * factor * 100) / 100;
        return Number.isInteger(scaled) ? String(scaled) : String(scaled);
    }

    async function addRequiredToShopping(btn) {
        if (state.submitting || !state.recipe) return;
        const needed = (state.recipe.ingredients || []).filter(
            i => !i.in_pantry && i.tier !== 'optional' && !state.confirmedAlts.has(i.food_name)
        );
        if (!needed.length) return;
        state.submitting = true;
        if (btn) btn.disabled = true;
        try {
            const items = needed.map(i => ({ name: i.food_name, qty: i.qty || '', unit: i.unit || '' }));
            const res = await root.api('recipe_shopping_add', {}, 'POST', { items }, {}, 20000);
            if (typeof root.showToast === 'function') {
                root.showToast(
                    res && res.success ? `Added ${items.length} item(s) to Shopping List` : 'Could not add items',
                    res && res.success ? 'success' : 'error'
                );
            }
        } catch (_) {
            if (typeof root.showToast === 'function') root.showToast('Connection error', 'error');
        } finally {
            state.submitting = false;
            if (btn) btn.disabled = false;
        }
    }

    async function importRecipeToBook(btn) {
        if (state.submitting || !state.recipe) return;
        state.submitting = true;
        if (btn) btn.disabled = true;
        try {
            const res = await root.api('mealie_import', {}, 'POST', { slug: state.recipe.slug }, {}, 60000);
            if (res && res.success) {
                if (typeof root.showToast === 'function') root.showToast('Saved to Recipe Book', 'success');
                if (typeof root.loadRecipeArchive === 'function') {
                    root._recipeArchiveCache = null;
                    root.loadRecipeArchive();
                }
            }
        } catch (_) {
            if (typeof root.showToast === 'function') root.showToast('Connection error', 'error');
        } finally {
            state.submitting = false;
            if (btn) btn.disabled = false;
        }
    }

    function render() {
        const backdrop = document.getElementById('rc-detail-backdrop');
        if (!backdrop) return;
        backdrop.classList.toggle('is-fullscreen', state.fullScreen);

        const card = document.getElementById('rc-detail-card');
        if (!card) return;
        if (!state.recipe) {
            card.innerHTML = '<div class="rc-topbar"><button type="button" class="recipe-filter-chip" onclick="closeMealieRecipeDetail()">← Back</button></div><p class="settings-hint" style="padding:32px;text-align:center;">Loading recipe…</p>';
            return;
        }

        const r = state.recipe;
        const factor = state.servings / Math.max(1, r.servings || 4);
        const ings = Array.isArray(r.ingredients) ? r.ingredients : [];
        const inPantry = ings.filter(i => i.in_pantry && i.tier !== 'free_staple');
        const missing = ings.filter(i => !i.in_pantry);
        const shopCount = missing.filter(i => i.tier !== 'optional' && !state.confirmedAlts.has(i.food_name)).length;

        const missingHtml = missing.length ? `
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px;">
                <strong style="font-size:0.82rem;color:#f59e0b;">Missing (${missing.length})</strong>
                ${shopCount > 0
                    ? `<button type="button" class="recipe-filter-chip is-active" onclick="window._rcDetailAddShop(this)">🛒 Add ${shopCount} required</button>`
                    : '<span class="rc-badge rc-badge-ready">✓ All covered</span>'}
            </div>
            <ul class="rc-ing-list" style="margin-bottom:12px;">
                ${missing.map(i => {
                    const qtyTxt = `${scaleQty(i.qty, factor)} ${i.unit || ''}`.trim();
                    if (i.tier === 'possible_alt' && i.alternative) {
                        const ok = state.confirmedAlts.has(i.food_name);
                        const alt = i.alternative;
                        return `<li class="rc-ing-item">
                            <div class="rc-ing-main"><strong>${esc(i.food_name)}</strong><span style="color:var(--text-muted)">${esc(qtyTxt)}</span></div>
                            <div class="rc-alt-row">
                                <span>💡 Possible alt: <strong>${esc(alt.product_name)}</strong> (${esc(alt.ratio)}${alt.note ? ' · ' + esc(alt.note) : ''})</span>
                                <button type="button" class="recipe-filter-chip ${ok ? 'is-active' : ''}" data-rc-alt-food="${esc(i.food_name)}">${ok ? '✓ Using alt' : 'Verify & use'}</button>
                            </div>
                        </li>`;
                    }
                    if (i.tier === 'optional') {
                        return `<li class="rc-ing-item" style="opacity:0.75;">
                            <div class="rc-ing-main"><span>${esc(i.food_name)} <em style="font-size:0.74rem;color:var(--text-muted);">(optional)</em></span><span style="color:var(--text-muted)">${esc(qtyTxt)}</span></div>
                        </li>`;
                    }
                    return `<li class="rc-ing-item">
                        <div class="rc-ing-main"><strong>${esc(i.food_name)}</strong><span style="color:var(--text-muted)">${esc(qtyTxt)}</span></div>
                    </li>`;
                }).join('')}
            </ul>` : '';

        card.innerHTML = `
            <div class="rc-topbar">
                <button type="button" class="recipe-filter-chip" onclick="closeMealieRecipeDetail()">← Back</button>
                <div style="display:flex;gap:6px;">
                    <button type="button" class="recipe-filter-chip ${state.wakeLock ? 'is-active' : ''}" onclick="window._rcDetailWakeLock()">${state.wakeLock ? '🔒 Awake' : '🔓 Awake'}</button>
                    <button type="button" class="recipe-filter-chip" onclick="window._rcDetailFullScreen()">${state.fullScreen ? '↙ Collapse' : '⛶ Full screen'}</button>
                </div>
            </div>
            ${r.has_image ? `<img id="rc-detail-hero-img" class="rc-detail-hero" ${state.heroBlobUrl ? `src="${state.heroBlobUrl}"` : 'style="display:none;"'} alt="" decoding="async">` : ''}
            <div class="rc-detail-content">
                <div style="display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:8px;">
                    <div>
                        <h2 style="margin:0;font-size:1.15rem;line-height:1.25;">${esc(r.title)}</h2>
                        <div class="rc-card-meta" style="margin-top:4px;">${r.total_minutes ? `⏱️ ${r.total_minutes} min · ` : ''}🍽️ ${state.servings} serv</div>
                    </div>
                    <div style="display:inline-flex;align-items:center;gap:6px;">
                        <button type="button" class="recipe-filter-chip" onclick="window._rcDetailScale(-1)">−</button>
                        <span style="font-size:0.82rem;font-weight:700;">${state.servings}</span>
                        <button type="button" class="recipe-filter-chip" onclick="window._rcDetailScale(1)">+</button>
                    </div>
                </div>
                <div class="rc-detail-cols">
                    <div class="rc-detail-ing-col">
                        ${missingHtml}
                        <strong style="font-size:0.82rem;color:#10b981;display:block;margin-bottom:6px;">In Your Pantry (${inPantry.length})</strong>
                        <ul class="rc-ing-list">
                            ${inPantry.map(i => `<li class="rc-ing-item"><div class="rc-ing-main"><span>✓ <strong>${esc(i.food_name)}</strong> <span style="color:var(--text-muted)">→ ${esc(i.product_name)}</span></span><span style="color:var(--text-muted)">${esc(`${scaleQty(i.qty, factor)} ${i.unit || ''}`.trim())}</span></div></li>`).join('')}
                        </ul>
                    </div>
                    <div>
                        <strong style="font-size:0.82rem;color:var(--text-muted);display:block;margin-bottom:6px;">Steps (tap to check off)</strong>
                        <ol class="rc-step-list">
                            ${(r.steps || []).map((st, idx) => {
                                const done = state.checkedSteps.has(idx);
                                return `<li class="rc-step-item ${done ? 'is-done' : ''}" onclick="window._rcDetailStep(${idx})"><span class="rc-step-num">${done ? '✓' : idx + 1}</span><span>${esc(st)}</span></li>`;
                            }).join('')}
                        </ol>
                        <div class="rc-actions">
                            <button type="button" class="btn btn-primary" style="flex:1 1 auto;" onclick="window._rcDetailSave(this)">📖 Save to Recipe Book</button>
                        </div>
                    </div>
                </div>
            </div>`;
    }

    async function openMealieRecipeDetail(slug) {
        if (!slug) return;
        if (state.abort) state.abort.abort();
        state.abort = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const mySeq = ++state.seq;
        state.open = true;
        state.recipe = null;
        state.checkedSteps = new Set();
        state.confirmedAlts = new Set();
        state.fullScreen = typeof window !== 'undefined' && window.innerWidth < 640;

        let backdrop = document.getElementById('rc-detail-backdrop');
        if (!backdrop) {
            backdrop = document.createElement('div');
            backdrop.id = 'rc-detail-backdrop';
            backdrop.className = 'rc-detail-backdrop';
            backdrop.onclick = (e) => {
                if (e.target === backdrop) { closeMealieRecipeDetail(); return; }
                const altBtn = e.target && e.target.closest ? e.target.closest('[data-rc-alt-food]') : null;
                if (altBtn) {
                    const food = altBtn.dataset.rcAltFood;
                    if (state.confirmedAlts.has(food)) state.confirmedAlts.delete(food);
                    else state.confirmedAlts.add(food);
                    render();
                }
            };
            backdrop.innerHTML = '<div id="rc-detail-card" class="rc-detail-card" role="dialog" aria-modal="true"></div>';
            document.body.appendChild(backdrop);
        }
        render();

        try {
            const opts = state.abort ? { signal: state.abort.signal } : {};
            const res = await root.api('mealie_recipe', { slug }, 'GET', null, opts, 20000);
            if (mySeq !== state.seq || !state.open) return;
            if (res && res.success && res.recipe) {
                state.recipe = res.recipe;
                state.servings = Math.max(1, Number(res.recipe.servings || 4));
                render();
                hydrateHeroImage(res.recipe, mySeq);
            } else {
                closeMealieRecipeDetail();
            }
        } catch (err) {
            if (mySeq !== state.seq || !state.open) return;
            if (err && err.name === 'AbortError') return;
            closeMealieRecipeDetail();
        }
    }

    if (typeof root._OVERLAY_CLOSERS === 'object' && root._OVERLAY_CLOSERS) {
        root._OVERLAY_CLOSERS['rc-detail-backdrop'] = closeMealieRecipeDetail;
    }

    root._rcDetailWakeLock = toggleWakeLock;
    root._rcDetailFullScreen = () => { state.fullScreen = !state.fullScreen; render(); };
    root._rcDetailScale = (d) => { state.servings = Math.max(1, state.servings + d); render(); };
    root._rcDetailStep = (i) => { state.checkedSteps.has(i) ? state.checkedSteps.delete(i) : state.checkedSteps.add(i); render(); };
    root._rcDetailToggleAlt = (name) => { state.confirmedAlts.has(name) ? state.confirmedAlts.delete(name) : state.confirmedAlts.add(name); render(); };
    root._rcDetailAddShop = addRequiredToShopping;
    root._rcDetailSave = importRecipeToBook;
    root.openMealieRecipeDetail = openMealieRecipeDetail;
    root.closeMealieRecipeDetail = closeMealieRecipeDetail;
})(typeof globalThis !== 'undefined' ? globalThis : window);
