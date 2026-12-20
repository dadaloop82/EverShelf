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
        uncheckedPantry: new Set(),
        deductedUids: new Set(),
        deductRows: [],
        deductDirty: false,
        deductUidSeq: 1,
        pantryOptions: null,
        pantryLoading: false,
        addProductId: '',
        addAmount: '1',
        finishPanelOpen: false,
        finishSaveToBook: true,
        seq: 0,
        abort: null,
        heroBlobUrl: null,
        submitting: false,
        imageUploading: false,
    };

    function esc(s) {
        return typeof root.escapeHtml === 'function'
            ? root.escapeHtml(String(s == null ? '' : s))
            : String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    function imageUrl(id, token) {
        const base = typeof root.API_BASE === 'string' ? root.API_BASE : 'api/index.php';
        const thumbBase = base.replace(/index\.php(\?.*)?$/i, 'mealie_thumb.php');
        return `${thumbBase}?id=${encodeURIComponent(id)}&size=full&v=${encodeURIComponent(token || '')}`;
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
                if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_wake_on'), 'info');
            } catch (_) {
                if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_wake_off'), 'info');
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

    function closeMealieRecipeDetail(fromHistory) {
        if (!fromHistory && typeof history !== 'undefined' && history.state && history.state.rcView === 'detail') {
            history.back();
            return;
        }
        if (state.abort) {
            state.abort.abort();
            state.abort = null;
        }
        revokeHeroBlob();
        releaseWakeLock();
        state.open = false;
        state.recipe = null;
        state.pantryOptions = null; // never reuse stale stock across sessions
        state.pantryLoading = false;
        state.finishPanelOpen = false;
        state.imageUploading = false;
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
                    res && res.success
                        ? root.t('recipes.rc_added_shopping', { n: items.length })
                        : root.t('recipes.rc_add_shopping_failed'),
                    res && res.success ? 'success' : 'error'
                );
            }
        } catch (_) {
            if (typeof root.showToast === 'function') root.showToast(root.t('error.connection'), 'error');
        } finally {
            state.submitting = false;
            if (btn) btn.disabled = false;
        }
    }

    function buildInitialDeductRows() {
        if (!state.recipe) return [];
        const r = state.recipe;
        const factor = state.servings / Math.max(1, r.servings || 4);
        const out = [];
        for (const i of (r.ingredients || [])) {
            if (i.in_pantry && i.tier !== 'free_staple' && i.product_id) {
                const key = `pantry:${i.product_id}:${i.food_name}`;
                if (state.uncheckedPantry.has(key)) continue;
                const conv = computeDefaultDeductQty(i.qty, i.unit, i.stock_unit, i.stock_qty, factor, i.food_name);
                out.push({
                    uid: `r${state.deductUidSeq++}`,
                    product_id: Number(i.product_id),
                    product_name: i.product_name,
                    location: i.location || 'dispensa',
                    unit: i.stock_unit || 'pz',
                    stock_qty: i.stock_qty,
                    amount: conv.amount,
                    origQty: i.qty || '',
                    origUnit: i.unit || '',
                    translationHint: conv.translated ? `${scaleQty(i.qty, factor)} ${i.unit || ''} → ${conv.estimated ? '~' : ''}${conv.amount} ${i.stock_unit || 'pz'}` : '',
                    sourceLabel: i.food_name,
                });
            } else if (!i.in_pantry && i.tier === 'possible_alt' && i.alternative && state.confirmedAlts.has(i.food_name)) {
                const alt = i.alternative;
                const conv = computeDefaultDeductQty(i.qty, i.unit, i.unit || 'pz', null, factor, i.food_name);
                out.push({
                    uid: `r${state.deductUidSeq++}`,
                    product_id: Number(alt.product_id),
                    product_name: alt.product_name,
                    location: alt.location || 'dispensa',
                    unit: i.unit || 'pz',
                    stock_qty: null,
                    amount: conv.amount,
                    origQty: i.qty || '',
                    origUnit: i.unit || '',
                    translationHint: '',
                    sourceLabel: `${i.food_name} (alt)`,
                });
            }
        }
        return out;
    }

    function syncDeductRowsWithPantryOptions() {
        if (!Array.isArray(state.pantryOptions) || !state.pantryOptions.length) return;
        const byPid = new Map(state.pantryOptions.map(o => [o.product_id, o]));
        const factor = state.recipe ? (state.servings / Math.max(1, state.recipe.servings || 4)) : 1;
        for (const row of state.deductRows) {
            const live = byPid.get(Number(row.product_id));
            if (live) {
                const unitChanged = row.unit !== live.unit;
                row.unit = live.unit;
                row.stock_qty = live.stock_qty;
                row.location = live.location;
                if (unitChanged && row.origQty) {
                    const conv = computeDefaultDeductQty(row.origQty, row.origUnit, live.unit, live.stock_qty, factor, row.sourceLabel || live.name);
                    row.amount = conv.amount;
                    row.translationHint = conv.translated
                        ? `${scaleQty(row.origQty, factor)} ${row.origUnit || ''} → ${conv.estimated ? '~' : ''}${conv.amount} ${live.unit}`
                        : '';
                }
            }
        }
    }

    function maybeRefreshDeductRows() {
        if (state.finishPanelOpen && !state.deductDirty) {
            state.deductRows = buildInitialDeductRows();
            syncDeductRowsWithPantryOptions();
        }
    }

    async function ensurePantryOptionsLoaded() {
        if (state.pantryOptions !== null || state.pantryLoading) return;
        const mySeq = state.seq;
        state.pantryLoading = true;
        try {
            const opts = state.abort ? { signal: state.abort.signal } : {};
            const res = await root.api('inventory_list', { for_recipe: 1 }, 'GET', null, opts, 15000);
            if (mySeq !== state.seq || !state.open) return;
            const rows = (res && Array.isArray(res.inventory)) ? res.inventory : [];
            const byPid = new Map();
            for (const row of rows) {
                const qty = parseFloat(row.quantity) || 0;
                const pid = Number(row.product_id || 0);
                if (qty <= 0 || pid <= 0) continue;
                if (!byPid.has(pid)) {
                    byPid.set(pid, {
                        product_id: pid,
                        name: String(row.name || ''),
                        location: String(row.location || 'dispensa'),
                        unit: String(row.unit || 'pz'),
                        stock_qty: qty,
                    });
                } else {
                    byPid.get(pid).stock_qty += qty;
                }
            }
            state.pantryOptions = Array.from(byPid.values()).sort((a, b) => a.name.localeCompare(b.name));
            syncDeductRowsWithPantryOptions();
        } catch (err) {
            if (mySeq !== state.seq || !state.open) return;
            if (err && err.name === 'AbortError') return;
            state.pantryOptions = [];
        } finally {
            if (mySeq === state.seq) {
                state.pantryLoading = false;
                if (state.open && state.finishPanelOpen) render();
            }
        }
    }

    function openFinishPanel() {
        state.finishPanelOpen = !state.finishPanelOpen;
        if (state.finishPanelOpen) {
            if (!state.deductDirty) {
                state.deductRows = buildInitialDeductRows();
                syncDeductRowsWithPantryOptions();
            }
            ensurePantryOptionsLoaded();
        }
        render();
        if (state.finishPanelOpen) {
            const panel = document.getElementById('rc-finish-panel');
            if (panel && typeof panel.scrollIntoView === 'function') {
                panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        }
    }

    function computeDefaultDeductQty(rawQty, ingUnit, stockUnit, stockQty, factor, foodName) {
        if (typeof root.translateRecipeUnit === 'function') {
            return root.translateRecipeUnit(rawQty, ingUnit, stockUnit, {
                scaleFactor: factor,
                foodName: foodName || '',
                stockQty,
            });
        }
        const parsed = parseFloat(String(rawQty || '').replace(',', '.'));
        const val = Number.isFinite(parsed) && parsed > 0 ? Math.round(parsed * factor * 100) / 100 : 1;
        return { amount: val > 0 ? val : 1, unit: stockUnit || 'pz', translated: false, estimated: false, note: '' };
    }

    function aggregateDeductPlan(rows) {
        const byPid = new Map();
        for (const r of (Array.isArray(rows) ? rows : [])) {
            const pid = Number(r.product_id || 0);
            const qty = parseFloat(String(r.amount ?? '').replace(',', '.'));
            if (!pid || !Number.isFinite(qty) || qty <= 0) continue;
            const stockQty = (typeof r.stock_qty === 'number' && Number.isFinite(r.stock_qty) && r.stock_qty > 0)
                ? r.stock_qty : null;
            if (!byPid.has(pid)) {
                byPid.set(pid, {
                    product_id: pid,
                    product_name: r.product_name || '',
                    location: r.location || 'dispensa',
                    unit: r.unit || 'pz',
                    stock_qty: stockQty,
                    requestedQty: qty,
                    clearAll: !!r.clearAll,
                    overStock: false,
                    uids: [r.uid],
                });
            } else {
                const acc = byPid.get(pid);
                acc.requestedQty = Math.round((acc.requestedQty + qty) * 1000) / 1000;
                if (r.clearAll) acc.clearAll = true;
                if (stockQty !== null && acc.stock_qty === null) acc.stock_qty = stockQty;
                acc.uids.push(r.uid);
            }
        }
        const plans = [];
        for (const p of byPid.values()) {
            p.requestedQty = Math.round(p.requestedQty * 1000) / 1000;
            if (p.stock_qty !== null && p.stock_qty > 0) {
                if (p.requestedQty > p.stock_qty + 1e-6) {
                    p.overStock = true;
                    p.clearAll = true;
                } else if (p.requestedQty >= p.stock_qty - 1e-6) {
                    p.clearAll = true;
                }
            }
            plans.push(p);
        }
        return plans;
    }

    function rowStatusHint(row, allRows) {
        const raw = String(row.amount ?? '').trim();
        const qty = parseFloat(raw.replace(',', '.'));
        if (raw !== '' && (!Number.isFinite(qty) || qty <= 0)) {
            return { text: root.t('recipes.rc_ignored_amount'), warn: true };
        }
        if (typeof row.stock_qty === 'number' && row.stock_qty > 0 && Number.isFinite(qty) && qty > 0) {
            const totalForPid = (allRows || []).reduce((sum, r) => {
                if (Number(r.product_id) !== Number(row.product_id)) return sum;
                const v = parseFloat(String(r.amount ?? '').replace(',', '.'));
                return sum + (Number.isFinite(v) && v > 0 ? v : 0);
            }, 0);
            const stockDisp = Math.round(row.stock_qty * 100) / 100;
            if (totalForPid > row.stock_qty + 1e-6) {
                return { text: root.t('recipes.rc_exceeds_stock', { qty: stockDisp, unit: row.unit }), warn: true };
            }
            if (row.clearAll || totalForPid >= row.stock_qty - 1e-6) {
                return { text: root.t('recipes.rc_clear_all', { qty: stockDisp, unit: row.unit }), warn: false };
            }
        }
        if (row.translationHint) {
            return { text: row.translationHint, warn: false };
        }
        return { text: '', warn: false };
    }

    async function executeFinish(shouldDeduct, btn) {
        if (state.submitting || !state.recipe) return;
        // Snapshot mutable state before awaits so closing the modal mid-flight never throws
        const recipeSlug = state.recipe.slug;
        const recipeTitle = state.recipe.title || recipeSlug;
        const saveToBook = !!state.finishSaveToBook;
        const itemsSnapshot = (state.finishPanelOpen || state.deductDirty)
            ? state.deductRows.map(r => ({ ...r }))
            : buildInitialDeductRows();
        const pendingRows = itemsSnapshot.filter(r => !state.deductedUids.has(r.uid));
        const plans = aggregateDeductPlan(pendingRows);
        const opPrefix = `rc_${Date.now().toString(36)}`;

        state.submitting = true;
        if (btn) btn.disabled = true;
        let deducted = 0;
        let alreadyEmpty = 0;
        let failed = 0;
        try {
            if (shouldDeduct) {
                for (const plan of plans) {
                    try {
                        if (plan.clearAll) {
                            // Clear all remaining stock across every location cleanly (no negative stock,
                            // no 0.003 rounding crumbs, no qty=0 ghost rows).
                            const res = await root.api('inventory_use', {}, 'POST', {
                                product_id: plan.product_id,
                                quantity: 0,
                                use_all: true,
                                location: '__all__',
                                notes: `Recipe: ${recipeTitle}`,
                                client_op_id: `${opPrefix}_${plan.product_id}_all`.slice(0, 64),
                            }, {}, 20000);
                            if (res && res.success) {
                                if ((res.removed || 0) > 0 || !res.already_empty) deducted++;
                                else alreadyEmpty++;
                                plan.uids.forEach(u => state.deductedUids.add(u));
                            } else {
                                failed++;
                            }
                        } else {
                            // Partial deduction; if stock spans multiple locations, follow up for any remainder.
                            let remainingToDeduct = plan.requestedQty;
                            let removedTotal = 0;
                            let hitEmpty = false;
                            let passError = false;
                            for (let pass = 0; pass < 4 && remainingToDeduct > 0.005; pass++) {
                                const res = await root.api('inventory_use', {}, 'POST', {
                                    product_id: plan.product_id,
                                    quantity: Math.round(remainingToDeduct * 1000) / 1000,
                                    location: plan.location || 'dispensa',
                                    notes: `Recipe: ${recipeTitle}`,
                                    confirm_duplicate: pass > 0,
                                    client_op_id: `${opPrefix}_${plan.product_id}_p${pass}`.slice(0, 64),
                                }, {}, 20000);
                                if (res && res.success) {
                                    const got = typeof res.removed === 'number' ? res.removed : remainingToDeduct;
                                    removedTotal += got;
                                    remainingToDeduct = Math.round((remainingToDeduct - got) * 1000) / 1000;
                                    if (got <= 0) break;
                                } else {
                                    const errTxt = String((res && res.error) || '').toLowerCase();
                                    if (errTxt.includes('not found') || (res && res.already_empty)) {
                                        hitEmpty = true;
                                    } else {
                                        passError = true;
                                    }
                                    break;
                                }
                            }
                            if (removedTotal > 0) {
                                deducted++;
                                plan.uids.forEach(u => state.deductedUids.add(u));
                            } else if (hitEmpty) {
                                alreadyEmpty++;
                                plan.uids.forEach(u => state.deductedUids.add(u));
                            } else if (passError) {
                                failed++;
                            }
                        }
                    } catch (_) {
                        failed++;
                    }
                }
            }

            if (saveToBook) {
                try {
                    const imp = await root.api('mealie_import', {}, 'POST', { slug: recipeSlug }, {}, 60000);
                    if (imp && imp.success && typeof root.loadRecipeArchive === 'function') {
                        root._recipeArchiveCache = null;
                        root.loadRecipeArchive();
                    }
                } catch (_) {}
            }

            if (typeof root.showToast === 'function') {
                if (shouldDeduct) {
                    const parts = [];
                    if (deducted > 0) parts.push(root.t('recipes.rc_deducted_n', { n: deducted }));
                    if (alreadyEmpty > 0) parts.push(root.t('recipes.rc_already_empty', { n: alreadyEmpty }));
                    if (failed > 0) parts.push(root.t('recipes.rc_skipped', { n: failed }));
                    const msg = parts.length
                        ? root.t('recipes.rc_finished_prefix', { detail: parts.join(' · ') })
                        : root.t('recipes.rc_finished_nothing');
                    root.showToast(msg, deducted > 0 ? 'success' : 'info');
                } else {
                    root.showToast(
                        saveToBook ? root.t('recipes.rc_finished_saved') : root.t('recipes.rc_cooking_done'),
                        'success'
                    );
                }
            }

            if (deducted > 0 || alreadyEmpty > 0) {
                state.pantryOptions = null;
                if (typeof root._rcCatalogInvalidate === 'function') {
                    root._rcCatalogInvalidate();
                }
                if (typeof root.loadInventory === 'function') {
                    try { root.loadInventory(); } catch (_) {}
                }
                if (typeof root._rcCatalogFilter === 'function' && root._rcState && root._rcState.open) {
                    root._rcCatalogFilter({});
                }
            }
            if (state.open) {
                state.finishPanelOpen = false;
                closeMealieRecipeDetail();
            }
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
                if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_saved_book'), 'success');
                if (typeof root.loadRecipeArchive === 'function') {
                    root._recipeArchiveCache = null;
                    root.loadRecipeArchive();
                }
            }
        } catch (_) {
            if (typeof root.showToast === 'function') root.showToast(root.t('error.connection'), 'error');
        } finally {
            state.submitting = false;
            if (btn) btn.disabled = false;
        }
    }

    /**
     * Take or pick a photo and make it the recipe's image IN MEALIE
     * (`POST ?action=mealie_recipe_image`: multipart, the server forwards it to Mealie and
     * refreshes the indexed token). The sheet repaints its hero with the new image at once.
     */
    async function uploadRecipeImage(file) {
        if (!file || !state.recipe || state.submitting || state.imageUploading) return;
        if (file.size > 12 * 1024 * 1024) {
            if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_photo_too_big'), 'error', 6000);
            return;
        }
        state.imageUploading = true;
        render();
        try {
            const form = new FormData();
            form.append('image', file);
            const auth = typeof root.apiAuthHeaders === 'function' ? root.apiAuthHeaders() : {};
            const base = typeof root.API_BASE === 'string' ? root.API_BASE : 'api/index.php';
            const res = await fetch(`${base}?action=mealie_recipe_image&slug=${encodeURIComponent(state.recipe.slug)}`, {
                method: 'POST',
                headers: { 'X-EverShelf-Request': '1', ...auth },
                body: form,
            });
            const data = await res.json().catch(() => null);
            if (!data || !data.success) {
                const key = (data && data.error_key) ? String(data.error_key) : 'recipes.rc_photo_failed';
                if (typeof root.showToast === 'function') root.showToast(root.t(key), 'error', 6000);
                return;
            }
            if (state.recipe) {
                state.recipe.image_token = String(data.image || state.recipe.image_token || '');
                state.recipe.has_image = true;
            }
            revokeHeroBlob();
            if (typeof root._rcCatalogInvalidate === 'function') root._rcCatalogInvalidate();
            if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_photo_saved'), 'success');
        } catch (_) {
            if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_photo_failed'), 'error', 6000);
        } finally {
            state.imageUploading = false;
            render();
            if (state.open && state.recipe) hydrateHeroImage(state.recipe, state.seq);
        }
    }

    function renderFinishPanel() {
        if (!state.finishPanelOpen) return '';
        const items = state.deductRows;
        const opts = Array.isArray(state.pantryOptions) ? state.pantryOptions : [];
        const optHtml = (selectedPid) => opts.map(o =>
            `<option value="${o.product_id}" ${Number(selectedPid) === o.product_id ? 'selected' : ''}>${esc(o.name)} (${esc(String(Math.round(o.stock_qty * 100) / 100))} ${esc(o.unit)})</option>`
        ).join('');

        return `
            <div id="rc-finish-panel" style="margin-top:12px;padding:12px;border-radius:12px;border:1px solid var(--brand-primary,#10b981);background:var(--bg,#0f172a);display:flex;flex-direction:column;gap:8px;">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;">
                    <strong style="font-size:0.84rem;">${esc(root.t('recipes.rc_finish_title'))}</strong>
                    <div style="display:flex;gap:6px;">
                        <button type="button" class="recipe-filter-chip" onclick="window._rcDetailResetDeduct()" title="${esc(root.t('recipes.rc_reset_title'))}">${esc(root.t('recipes.rc_reset'))}</button>
                        <button type="button" class="recipe-filter-chip" onclick="window._rcDetailToggleFinish()">✕</button>
                    </div>
                </div>
                <div style="font-size:0.75rem;color:var(--text-muted);">${esc(root.t('recipes.rc_finish_hint'))}</div>
                ${items.length ? `
                    <ul class="rc-ing-list">
                        ${items.map(it => {
                            const hint = rowStatusHint(it, items);
                            return `
                            <li class="rc-ing-item" style="background:var(--bg-card,#1e293b);gap:6px;">
                                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;">
                                    ${opts.length ? `
                                        <select data-rc-swap-uid="${esc(it.uid)}" style="flex:1 1 180px;min-width:0;padding:6px 8px;border-radius:8px;border:1px solid var(--surface-border,rgba(148,163,184,0.3));background:var(--bg,#0f172a);color:var(--text,inherit);font-size:16px;">
                                            ${optHtml(it.product_id)}
                                        </select>` : `<span style="flex:1 1 180px;min-width:0;overflow:hidden;text-overflow:ellipsis;font-size:0.86rem;">${esc(it.product_name)}</span>`}
                                    <div style="display:inline-flex;align-items:center;gap:6px;margin-left:auto;">
                                        <input type="number" inputmode="decimal" step="any" min="0" data-rc-deduct-uid="${esc(it.uid)}" value="${esc(it.amount)}" style="width:76px;padding:6px 8px;border-radius:8px;border:1px solid var(--surface-border,rgba(148,163,184,0.3));background:var(--bg,#0f172a);color:var(--text,inherit);font-size:16px;text-align:right;">
                                        <span style="font-size:0.78rem;color:var(--text-muted);min-width:24px;">${esc(it.unit)}</span>
                                        ${typeof it.stock_qty === 'number' && it.stock_qty > 0
                                            ? `<button type="button" class="recipe-filter-chip ${it.clearAll ? 'is-active' : ''}" data-rc-all-uid="${esc(it.uid)}" title="${esc(root.t('recipes.rc_all_title', { qty: String(Math.round(it.stock_qty * 100) / 100), unit: it.unit }))}" style="padding:4px 8px;">${esc(root.t('recipes.rc_all_btn'))}</button>`
                                            : ''}
                                        <button type="button" class="recipe-filter-chip" data-rc-remove-uid="${esc(it.uid)}" title="${esc(root.t('recipes.rc_remove'))}" style="padding:4px 10px;">✕</button>
                                    </div>
                                </div>
                                <div data-rc-hint-uid="${esc(it.uid)}" style="font-size:0.72rem;color:${hint.warn ? '#f59e0b' : 'var(--text-muted)'};${hint.text ? '' : 'display:none;'}">${hint.text ? `${hint.warn ? '⚠' : '⇄'} ${esc(hint.text)}` : ''}</div>
                            </li>`;
                        }).join('')}
                    </ul>` : `<p class="settings-hint" style="margin:0;">${esc(root.t('recipes.rc_no_deduct_items'))}</p>`}
                ${opts.length ? `
                    <datalist id="rc-pantry-datalist">
                        ${opts.map(o => `<option value="${esc(o.name)}"></option>`).join('')}
                    </datalist>
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;padding-top:6px;border-top:1px solid var(--surface-border,rgba(148,163,184,0.18));">
                        <input id="rc-add-pantry-input" list="rc-pantry-datalist" type="search" placeholder="${esc(root.t('recipes.add_pantry_placeholder'))}" style="flex:1 1 180px;min-width:0;padding:6px 8px;border-radius:8px;border:1px solid var(--surface-border,rgba(148,163,184,0.3));background:var(--bg-card,#1e293b);color:var(--text,inherit);font-size:16px;">
                        <input id="rc-add-pantry-amt" type="number" inputmode="decimal" step="any" min="0" value="${esc(state.addAmount)}" style="width:74px;padding:6px 8px;border-radius:8px;border:1px solid var(--surface-border,rgba(148,163,184,0.3));background:var(--bg-card,#1e293b);color:var(--text,inherit);font-size:16px;text-align:right;">
                        <button type="button" class="recipe-filter-chip" onclick="window._rcDetailAddRow()">${esc(root.t('recipes.rc_add_row'))}</button>
                    </div>` : (state.pantryLoading ? `<span style="font-size:0.74rem;color:var(--text-muted);">${esc(root.t('recipes.rc_loading_pantry'))}</span>` : '')}
                <label style="display:flex;align-items:center;gap:8px;font-size:0.8rem;cursor:pointer;">
                    <input type="checkbox" ${state.finishSaveToBook ? 'checked' : ''} onchange="window._rcDetailToggleSaveOpt(this)">
                    <span>${esc(root.t('recipes.rc_save_to_book_opt'))}</span>
                </label>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <button type="button" class="btn btn-primary" style="flex:1 1 auto;" ${!items.length ? 'disabled' : ''} onclick="window._rcDetailConfirmDeduct(this)">${esc(root.t('recipes.rc_confirm_deduct'))} (${items.length})</button>
                    <button type="button" class="recipe-filter-chip" onclick="window._rcDetailFinishNoDeduct(this)">${esc(root.t('recipes.rc_finish_no_deduct'))}</button>
                </div>
            </div>`;
    }

    function render() {
        const backdrop = document.getElementById('rc-detail-backdrop');
        if (!backdrop) return;
        backdrop.classList.toggle('is-fullscreen', state.fullScreen);

        const card = document.getElementById('rc-detail-card');
        if (!card) return;
        const prevScroll = card.scrollTop;
        if (!state.recipe) {
            card.innerHTML = `<div class="rc-topbar"><button type="button" class="recipe-filter-chip" onclick="closeMealieRecipeDetail()">${esc(root.t('btn.back'))}</button></div><p class="settings-hint" style="padding:32px;text-align:center;">${esc(root.t('recipes.rc_loading_recipe'))}</p>`;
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
                <strong style="font-size:0.82rem;color:#f59e0b;">${esc(root.t('recipes.rc_missing_header', { n: missing.length }))}</strong>
                ${shopCount > 0
                    ? `<button type="button" class="recipe-filter-chip is-active" onclick="window._rcDetailAddShop(this)">${esc(root.t('recipes.rc_add_required', { n: shopCount }))}</button>`
                    : `<span class="rc-badge rc-badge-ready">${esc(root.t('recipes.rc_all_covered'))}</span>`}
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
                                <span>${esc(root.t('recipes.rc_possible_alt'))} <strong>${esc(alt.product_name)}</strong> (${esc(alt.ratio)}${alt.note ? ' · ' + esc(alt.note) : ''})</span>
                                <button type="button" class="recipe-filter-chip ${ok ? 'is-active' : ''}" data-rc-alt-food="${esc(i.food_name)}">${ok ? esc(root.t('recipes.rc_use_alt')) : esc(root.t('recipes.rc_verify_use'))}</button>
                            </div>
                        </li>`;
                    }
                    if (i.tier === 'optional') {
                        return `<li class="rc-ing-item" style="opacity:0.75;">
                            <div class="rc-ing-main"><span>${esc(i.food_name)} <em style="font-size:0.74rem;color:var(--text-muted);">(${esc(root.t('recipes.rc_optional'))})</em></span><span style="color:var(--text-muted)">${esc(qtyTxt)}</span></div>
                        </li>`;
                    }
                    return `<li class="rc-ing-item">
                        <div class="rc-ing-main"><strong>${esc(i.food_name)}</strong><span style="color:var(--text-muted)">${esc(qtyTxt)}</span></div>
                    </li>`;
                }).join('')}
            </ul>` : '';

        // Mealie's default «new recipe» template is not a dish: one placeholder step and
        // «1 Cup Flour». Say why the sheet is empty instead of pretending to cook it.
        const placeholderHtml = r.placeholder ? `
            <div class="rc-placeholder-note" style="margin:10px 0;padding:12px 14px;border-radius:12px;border:1px solid var(--surface-border,rgba(148,163,184,0.3));background:var(--bg-card,#1e293b);">
                <strong style="display:block;font-size:0.9rem;margin-bottom:4px;">${esc(root.t('recipes.rc_placeholder_title'))}</strong>
                <p class="settings-hint" style="margin:0;">${esc(root.t('recipes.rc_placeholder_note'))}</p>
            </div>` : '';

        card.innerHTML = `
            <div class="rc-topbar">
                <button type="button" class="recipe-filter-chip" onclick="closeMealieRecipeDetail()">${esc(root.t('btn.back'))}</button>
                <div style="display:flex;gap:6px;">
                    <button type="button" class="recipe-filter-chip" onclick="window._rcDetailPickImage()" ${state.imageUploading ? 'disabled' : ''}>${esc(state.imageUploading ? root.t('recipes.rc_photo_uploading') : root.t('recipes.rc_photo_btn'))}</button>
                    <button type="button" class="recipe-filter-chip ${state.wakeLock ? 'is-active' : ''}" onclick="window._rcDetailWakeLock()">${esc(state.wakeLock ? root.t('recipes.rc_awake_on') : root.t('recipes.rc_awake_off'))}</button>
                    <button type="button" class="recipe-filter-chip" onclick="window._rcDetailFullScreen()">${esc(state.fullScreen ? root.t('recipes.rc_collapse') : root.t('recipes.rc_fullscreen'))}</button>
                </div>
            </div>
            ${r.has_image ? `<img id="rc-detail-hero-img" class="rc-detail-hero" ${state.heroBlobUrl ? `src="${state.heroBlobUrl}"` : 'style="display:none;"'} alt="" decoding="async">` : ''}
            <div class="rc-detail-content">
                <div style="display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:8px;">
                    <div>
                        <h2 style="margin:0;font-size:1.15rem;line-height:1.25;">${esc(r.title)}</h2>
                        <div class="rc-card-meta" style="margin-top:4px;">${r.total_minutes ? `⏱️ ${r.total_minutes} min · ` : ''}🍽️ ${esc(root.t('recipes.rc_serv', { n: state.servings }))}</div>
                        ${((r.categories && r.categories.length) || (r.tags && r.tags.length)) ? `
                            <div class="rc-detail-tags">
                                ${(r.categories || []).map(c => `<button type="button" class="rc-tag-pill" data-rc-jump-kind="category" data-rc-jump-val="${esc(c)}">📂 ${esc(c)}</button>`).join('')}
                                ${(r.tags || []).map(t => `<button type="button" class="rc-tag-pill" data-rc-jump-kind="tag" data-rc-jump-val="${esc(t)}">🏷️ ${esc(t)}</button>`).join('')}
                            </div>` : ''}
                    </div>
                    <div style="display:inline-flex;align-items:center;gap:6px;">
                        <button type="button" class="recipe-filter-chip" onclick="window._rcDetailScale(-1)">−</button>
                        <span style="font-size:0.82rem;font-weight:700;">${state.servings}</span>
                        <button type="button" class="recipe-filter-chip" onclick="window._rcDetailScale(1)">+</button>
                    </div>
                </div>
                ${placeholderHtml}
                <div class="rc-detail-cols"${r.placeholder ? ' hidden' : ''}>
                    <div class="rc-detail-ing-col">
                        ${missingHtml}
                        <strong style="font-size:0.82rem;color:#10b981;display:block;margin-bottom:6px;">${esc(root.t('recipes.rc_in_pantry', { n: inPantry.length }))}</strong>
                        <ul class="rc-ing-list">
                            ${inPantry.map(i => {
                                const pKey = `pantry:${i.product_id}:${i.food_name}`;
                                const checked = !state.uncheckedPantry.has(pKey);
                                return `<li class="rc-ing-item">
                                    <div class="rc-ing-main">
                                        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;min-width:0;">
                                            <input type="checkbox" data-rc-pantry-key="${esc(pKey)}" ${checked ? 'checked' : ''}>
                                            <span><strong>${esc(i.food_name)}</strong> <span style="color:var(--text-muted)">→ ${esc(i.product_name)}</span></span>
                                        </label>
                                        <span style="color:var(--text-muted);flex-shrink:0;">${esc(`${scaleQty(i.qty, factor)} ${i.unit || ''}`.trim())}</span>
                                    </div>
                                </li>`;
                            }).join('')}
                        </ul>
                    </div>
                    <div>
                        <strong style="font-size:0.82rem;color:var(--text-muted);display:block;margin-bottom:6px;">${esc(root.t('recipes.rc_steps'))}</strong>
                        <ol class="rc-step-list">
                            ${(r.steps || []).map((st, idx) => {
                                const done = state.checkedSteps.has(idx);
                                return `<li class="rc-step-item ${done ? 'is-done' : ''}" onclick="window._rcDetailStep(${idx})"><span class="rc-step-num">${done ? '✓' : idx + 1}</span><span>${esc(st)}</span></li>`;
                            }).join('')}
                        </ol>
                        ${renderFinishPanel()}
                        <div class="rc-actions">
                            <button type="button" class="btn btn-primary" style="flex:1 1 auto;" onclick="window._rcDetailToggleFinish()">🍳 ${esc(root.t('recipes.rc_finish_deduct_btn'))} (${state.finishPanelOpen ? state.deductRows.length : buildInitialDeductRows().length})</button>
                            <button type="button" class="recipe-filter-chip" onclick="window._rcDetailFinishNoDeduct(this)">${esc(root.t('recipes.rc_finish_btn'))}</button>
                            <button type="button" class="recipe-filter-chip" onclick="window._rcDetailSave(this)">${esc(root.t('recipes.rc_save_book_btn'))}</button>
                        </div>
                    </div>
                </div>
            </div>`;
    }

    async function openMealieRecipeDetail(slug, fromHistory) {
        if (!slug) return;
        if (!fromHistory) {
            try {
                if (typeof history !== 'undefined' && (!history.state || history.state.rcView !== 'detail' || history.state.slug !== slug)) {
                    history.pushState({ rcView: 'detail', slug }, '');
                }
            } catch (_) {}
        }
        if (state.abort) state.abort.abort();
        state.abort = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const mySeq = ++state.seq;
        state.open = true;
        state.recipe = null;
        state.checkedSteps = new Set();
        state.confirmedAlts = new Set();
        state.uncheckedPantry = new Set();
        state.deductedUids = new Set();
        state.deductRows = [];
        state.deductDirty = false;
        state.pantryOptions = null;
        state.pantryLoading = false;
        state.finishPanelOpen = false;
        state.finishSaveToBook = true;
        state.fullScreen = typeof window !== 'undefined' && window.innerWidth < 640;

        let backdrop = document.getElementById('rc-detail-backdrop');
        if (!backdrop) {
            backdrop = document.createElement('div');
            backdrop.id = 'rc-detail-backdrop';
            backdrop.className = 'rc-detail-backdrop';
            backdrop.onclick = (e) => {
                if (e.target === backdrop) {
                    if (!state.submitting) closeMealieRecipeDetail();
                    return;
                }
                const jumpBtn = e.target && e.target.closest ? e.target.closest('[data-rc-jump-kind]') : null;
                if (jumpBtn) {
                    const kind = jumpBtn.dataset.rcJumpKind;
                    const val = jumpBtn.dataset.rcJumpVal || '';
                    closeMealieRecipeDetail();
                    if (typeof root._rcCatalogFilter === 'function') {
                        root._rcCatalogFilter(kind === 'category' ? { category: val, tags: [] } : { tags: val ? [val] : [], category: '' });
                    }
                    return;
                }
                const altBtn = e.target && e.target.closest ? e.target.closest('[data-rc-alt-food]') : null;
                if (altBtn) {
                    const food = altBtn.dataset.rcAltFood;
                    if (state.confirmedAlts.has(food)) state.confirmedAlts.delete(food);
                    else state.confirmedAlts.add(food);
                    maybeRefreshDeductRows();
                    render();
                    return;
                }
                const pCb = e.target && e.target.closest ? e.target.closest('input[data-rc-pantry-key]') : null;
                if (pCb) {
                    const k = pCb.dataset.rcPantryKey;
                    if (pCb.checked) state.uncheckedPantry.delete(k);
                    else state.uncheckedPantry.add(k);
                    maybeRefreshDeductRows();
                    render();
                    return;
                }
                const allBtn = e.target && e.target.closest ? e.target.closest('[data-rc-all-uid]') : null;
                if (allBtn) {
                    const row = state.deductRows.find(r => r.uid === allBtn.dataset.rcAllUid);
                    if (row && typeof row.stock_qty === 'number' && row.stock_qty > 0) {
                        state.deductDirty = true;
                        row.clearAll = true;
                        row.amount = Math.round(row.stock_qty * 100) / 100;
                        render();
                    }
                    return;
                }
                const rmBtn = e.target && e.target.closest ? e.target.closest('[data-rc-remove-uid]') : null;
                if (rmBtn) {
                    const uid = rmBtn.dataset.rcRemoveUid;
                    state.deductDirty = true;
                    state.deductRows = state.deductRows.filter(row => row.uid !== uid);
                    render();
                }
            };
            backdrop.addEventListener('input', (e) => {
                const inp = e.target && e.target.closest ? e.target.closest('input[data-rc-deduct-uid]') : null;
                if (inp) {
                    const row = state.deductRows.find(r => r.uid === inp.dataset.rcDeductUid);
                    if (row) {
                        row.amount = inp.value;
                        const num = parseFloat(String(inp.value || '').replace(',', '.'));
                        if (row.clearAll && typeof row.stock_qty === 'number' && Number.isFinite(num) && num < row.stock_qty - 1e-6) {
                            row.clearAll = false;
                        }
                        state.deductDirty = true;
                        // Refresh inline hints for all rows sharing this product_id without stealing input focus
                        for (const r of state.deductRows) {
                            if (Number(r.product_id) !== Number(row.product_id)) continue;
                            const hintEl = backdrop.querySelector(`[data-rc-hint-uid="${r.uid}"]`);
                            if (!hintEl) continue;
                            const h = rowStatusHint(r, state.deductRows);
                            if (h.text) {
                                hintEl.style.display = '';
                                hintEl.style.color = h.warn ? '#f59e0b' : 'var(--text-muted)';
                                hintEl.textContent = `${h.warn ? '⚠' : '⇄'} ${h.text}`;
                            } else {
                                hintEl.style.display = 'none';
                                hintEl.textContent = '';
                            }
                        }
                    }
                }
            });
            backdrop.addEventListener('change', (e) => {
                const photoInp = (e.target && e.target.id === 'rc-detail-photo-input') ? e.target : null;
                if (photoInp) {
                    const file = photoInp.files && photoInp.files[0];
                    photoInp.value = '';
                    if (file) uploadRecipeImage(file);
                    return;
                }
                const sel = e.target && e.target.closest ? e.target.closest('select[data-rc-swap-uid]') : null;
                if (sel && Array.isArray(state.pantryOptions)) {
                    const row = state.deductRows.find(r => r.uid === sel.dataset.rcSwapUid);
                    const picked = state.pantryOptions.find(o => o.product_id === Number(sel.value));
                    if (row && picked) {
                        state.deductDirty = true;
                        row.clearAll = false;
                        row.product_id = picked.product_id;
                        row.product_name = picked.name;
                        row.location = picked.location;
                        row.unit = picked.unit;
                        row.stock_qty = picked.stock_qty;
                        if (row.origQty) {
                            const factor = state.recipe ? (state.servings / Math.max(1, state.recipe.servings || 4)) : 1;
                            const conv = computeDefaultDeductQty(row.origQty, row.origUnit, picked.unit, picked.stock_qty, factor, row.sourceLabel || picked.name);
                            row.amount = conv.amount;
                            row.translationHint = conv.translated
                                ? `${scaleQty(row.origQty, factor)} ${row.origUnit || ''} → ${conv.estimated ? '~' : ''}${conv.amount} ${picked.unit}`
                                : '';
                        }
                        render();
                    }
                }
            });
            backdrop.innerHTML = '<div id="rc-detail-card" class="rc-detail-card" role="dialog" aria-modal="true"></div>'
                // No `capture`: the OS chooser offers both the camera and the gallery/files.
                + '<input type="file" id="rc-detail-photo-input" accept="image/*" style="display:none">';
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
    root._rcDetailScale = (d) => {
        state.servings = Math.max(1, state.servings + d);
        maybeRefreshDeductRows();
        render();
    };
    root._rcDetailStep = (i) => { state.checkedSteps.has(i) ? state.checkedSteps.delete(i) : state.checkedSteps.add(i); render(); };
    root._rcDetailToggleAlt = (name) => { state.confirmedAlts.has(name) ? state.confirmedAlts.delete(name) : state.confirmedAlts.add(name); render(); };
    root._rcDetailAddShop = addRequiredToShopping;
    root._rcDetailSave = importRecipeToBook;
    root._rcDetailToggleFinish = openFinishPanel;
    root._rcDetailResetDeduct = () => {
        state.uncheckedPantry = new Set();
        state.deductDirty = false;
        state.deductRows = buildInitialDeductRows();
        syncDeductRowsWithPantryOptions();
        state.addProductId = '';
        state.addAmount = '1';
        if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_reset_done'), 'info');
        render();
    };
    root._rcDetailPickImage = () => {
        const inp = document.getElementById('rc-detail-photo-input');
        if (!inp) return;
        inp.value = '';
        inp.click();
    };
    root._rcDetailToggleSaveOpt = (el) => { state.finishSaveToBook = !!(el && el.checked); };
    root._rcDetailAddRow = () => {
        const inp = document.getElementById('rc-add-pantry-input');
        const amtEl = document.getElementById('rc-add-pantry-amt');
        const typed = String(inp && inp.value || '').trim().toLowerCase();
        if (!typed || !Array.isArray(state.pantryOptions)) return;
        const picked = state.pantryOptions.find(o => o.name.toLowerCase() === typed)
            || state.pantryOptions.find(o => o.name.toLowerCase().includes(typed));
        if (!picked) {
            if (typeof root.showToast === 'function') root.showToast(root.t('recipes.rc_pick_stocked'), 'info');
            return;
        }
        const amt = parseFloat(String(amtEl && amtEl.value || '1').replace(',', '.')) || 1;
        state.deductDirty = true;
        state.deductRows.push({
            uid: `r${state.deductUidSeq++}`,
            product_id: picked.product_id,
            product_name: picked.name,
            location: picked.location,
            unit: picked.unit,
            stock_qty: picked.stock_qty,
            amount: amt,
            origQty: '',
            origUnit: '',
            translationHint: '',
            sourceLabel: picked.name,
        });
        state.addProductId = '';
        state.addAmount = '1';
        render();
    };
    root._rcDetailConfirmDeduct = (btn) => executeFinish(true, btn);
    root._rcDetailFinishNoDeduct = (btn) => executeFinish(false, btn);
    root._rcPlanDeductions = aggregateDeductPlan;
    root._rcRowStatusHint = rowStatusHint;
    root.openMealieRecipeDetail = openMealieRecipeDetail;
    root.closeMealieRecipeDetail = closeMealieRecipeDetail;
})(typeof globalThis !== 'undefined' ? globalThis : window);
