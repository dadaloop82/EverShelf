/**
 * EverShelf core — the on-device AI (v2.7.1), the browser half of `LocalAi.kt`.
 *
 * The standalone Android app can run a recipe model ON THE PHONE: no API key, no internet
 * after the download, nothing sent anywhere. Three rules this file exists to keep:
 *
 *  1. **Nothing is downloaded without consent.** [localAiOfferOnBoot] asks once, with the
 *     size on the button, and never on a phone that cannot run it (`supported: false`).
 *  2. **The model is not in the APK**: the shell downloads it (progress polled here) into
 *     `filesDir/models/`, outside the payload. `localAiStatus().progress` drives the bar.
 *  3. **It becomes the AI, and Google stays one tap away**: after the download the shell
 *     writes `AI_PROVIDER=llama` + the loopback URL into the phone's `.env`, i.e. the
 *     provider the payload already knows; Settings → AI can still switch back to Gemini.
 *
 * Every function is a no-op in a browser (there is no `_standaloneBridge`): the web app
 * keeps using Gemini / a local server of its own.
 */

/** The shell bridge, or null when this is the web app. */
function localAiShell() {
    try {
        if (typeof _standaloneBridge !== 'undefined'
            && typeof _standaloneBridge.localAiStatus === 'function') {
            return _standaloneBridge;
        }
    } catch (_) { /* no bridge */ }
    return null;
}

function localAiAvailable() { return !!localAiShell(); }

/** The shell's status object, or null. */
function localAiStatus() {
    const shell = localAiShell();
    if (!shell) return null;
    try {
        const raw = shell.localAiStatus();
        const parsed = typeof raw === 'string' ? JSON.parse(raw || '{}') : raw;
        return parsed && typeof parsed === 'object' ? parsed : null;
    } catch (_) {
        return null;
    }
}

/** Snapshot re-render of a dialog that is open: the poll only paints, it never re-asks. */
const LOCAL_AI_POLL_MS = 1000;
let _localAiPollTimer = 0;
let _localAiDialogOpen = false;

function _localAiBytesText(bytes) {
    const mb = Math.round((Number(bytes) || 0) / (1024 * 1024));
    return String(mb);
}

function _localAiStopPoll() {
    if (_localAiPollTimer) { clearInterval(_localAiPollTimer); _localAiPollTimer = 0; }
}

function _localAiStartPoll() {
    _localAiStopPoll();
    _localAiPollTimer = setInterval(() => {
        if (!_localAiDialogOpen) { _localAiStopPoll(); return; }
        const st = localAiStatus();
        if (!st) { _localAiStopPoll(); return; }
        _localAiPaint(st);
        if (!st.downloading) {
            _localAiStopPoll();
            // A finished download becomes the household's AI: one call, no second question.
            if (st.installed && !st.active) _localAiActivate(true);
            _localAiRenderCard();
        }
    }, LOCAL_AI_POLL_MS);
}

/** Ask the shell to use (or stop using) this phone's model. */
function _localAiActivate(on) {
    const shell = localAiShell();
    if (!shell) return false;
    try {
        const ok = shell.localAiActivate(!!on);
        if (ok && typeof showToast === 'function') {
            showToast(t(on ? 'local_ai.active' : 'local_ai.gemini'), 'success');
        }
        // The provider changed under the settings page: read it back.
        if (typeof _syncAiProviderUi === 'function') _syncAiProviderUi();
        if (typeof refreshCurrentPage === 'function') { try { refreshCurrentPage(); } catch (_) {} }
        return ok;
    } catch (_) {
        return false;
    }
}

function _localAiDownload() {
    const shell = localAiShell();
    if (!shell) return false;
    try {
        return shell.localAiDownload('', '');
    } catch (_) {
        return false;
    }
}

function _localAiRemove() {
    const shell = localAiShell();
    if (!shell) return false;
    try {
        return shell.localAiRemove();
    } catch (_) {
        return false;
    }
}

/** Which of the six situations the status describes. */
function _localAiState(st) {
    if (!st || st.supported === false) return 'unsupported';
    if (st.downloading) return 'downloading';
    if (st.error) return 'error';
    if (st.installed) return st.active ? 'active' : 'installed';
    return 'offer';
}

function _localAiUnsupportedText(st) {
    const why = (st && st.reason) || 'abi';
    if (why === 'ram') return t('local_ai.unsupported_ram');
    if (why === 'storage') return t('local_ai.unsupported_storage');
    return t('local_ai.unsupported_abi');
}

/** The overlay, created once. */
function _localAiOverlay() {
    let el = document.getElementById('local-ai-overlay');
    if (el) return el;
    el = document.createElement('div');
    el.id = 'local-ai-overlay';
    el.className = 'modal-overlay local-ai-overlay';
    el.style.display = 'none';
    el.innerHTML = '<div class="modal-content local-ai-dialog" role="dialog" aria-modal="true" '
        + 'aria-labelledby="local-ai-title"><div id="local-ai-body"></div></div>';
    document.body.appendChild(el);
    el.addEventListener('click', (e) => { if (e.target === el) localAiDialogClose(); });
    return el;
}

/** Open the dialog on the current status. */
function localAiDialogOpen() {
    if (!localAiShell()) return;
    const st = localAiStatus();
    if (!st) return;
    _localAiDialogOpen = true;
    _localAiOverlay().style.display = 'flex';
    _localAiPaint(st);
    if (st.downloading) _localAiStartPoll();
}

function localAiDialogClose() {
    _localAiDialogOpen = false;
    _localAiStopPoll();
    const el = document.getElementById('local-ai-overlay');
    if (el) el.style.display = 'none';
}

/** Paint the dialog (and nothing else) from one status snapshot. */
function _localAiPaint(st) {
    const host = document.getElementById('local-ai-body');
    if (!host) return;
    const state = _localAiState(st);
    const sizeMb = String((st && st.sizeMb) || 530);
    const total = (st && st.totalBytes) || 0;
    const done = (st && st.bytes) || 0;
    const pct = Math.max(0, Math.min(100, Number((st && st.progress) || 0)));

    let title = t('local_ai.wow_title');
    let body = t('local_ai.wow_body');
    let note = t('local_ai.size_note', { mb: sizeMb }) + ' ' + t('local_ai.gemini_kept');
    let actions = `<button type="button" class="btn btn-primary" onclick="localAiDownloadClick()">`
        + `<span aria-hidden="true">📥</span> ${escapeHtml(t('local_ai.download', { mb: sizeMb }))}</button>`
        + `<button type="button" class="btn btn-secondary" onclick="localAiDialogClose()">${escapeHtml(t('local_ai.later'))}</button>`;

    if (state === 'downloading') {
        title = t('local_ai.downloading_title');
        body = t('local_ai.downloading', { done: _localAiBytesText(done), total: _localAiBytesText(total || 0) });
        note = t('local_ai.wow_body');
        actions = `<button type="button" class="btn btn-secondary" onclick="localAiCancelClick()">`
            + `${escapeHtml(t('local_ai.cancel'))}</button>`;
    } else if (state === 'installed') {
        title = t('local_ai.installed_title');
        body = t('local_ai.inactive');
        note = t('local_ai.gemini_kept');
        actions = `<button type="button" class="btn btn-primary" onclick="localAiActivateClick(true)">`
            + `<span aria-hidden="true">✅</span> ${escapeHtml(t('local_ai.activate'))}</button>`
            + `<button type="button" class="btn btn-secondary" onclick="localAiRemoveClick()">${escapeHtml(t('local_ai.remove'))}</button>`;
    } else if (state === 'active') {
        title = t('local_ai.ready');
        body = t('local_ai.active');
        note = t('local_ai.gemini_kept');
        actions = `<button type="button" class="btn btn-primary" onclick="localAiDialogClose()">${escapeHtml(t('local_ai.close'))}</button>`
            + `<button type="button" class="btn btn-secondary" onclick="localAiActivateClick(false)">${escapeHtml(t('local_ai.gemini'))}</button>`;
    } else if (state === 'error') {
        title = t('local_ai.error_title');
        body = t('local_ai.error', { reason: (st && st.error) || '' });
        note = t('local_ai.wow_body');
        actions = `<button type="button" class="btn btn-primary" onclick="localAiDownloadClick()">`
            + `${escapeHtml(t('local_ai.retry'))}</button>`
            + `<button type="button" class="btn btn-secondary" onclick="localAiDialogClose()">${escapeHtml(t('local_ai.later'))}</button>`;
    } else if (state === 'unsupported') {
        title = t('local_ai.title');
        body = _localAiUnsupportedText(st);
        note = t('local_ai.gemini_kept');
        actions = `<button type="button" class="btn btn-secondary" onclick="localAiDialogClose()">${escapeHtml(t('local_ai.close'))}</button>`;
    }

    host.innerHTML = `
        <div class="local-ai-hero"><img src="assets/img/shelfy/shelfy-avatar-192.png" alt="" width="96" height="96" decoding="async"></div>
        <h3 id="local-ai-title" class="local-ai-title">${escapeHtml(title)}</h3>
        <p class="local-ai-text">${escapeHtml(body)}</p>
        ${state === 'downloading' ? `<div class="local-ai-progress" role="progressbar" aria-valuenow="${pct}" aria-valuemin="0" aria-valuemax="100">
            <span style="width:${pct}%"></span></div>` : ''}
        <p class="local-ai-note">${escapeHtml(note)}</p>
        <div class="local-ai-actions">${actions}</div>`;
}

function localAiDownloadClick() {
    _localAiDownload();
    const st = localAiStatus();
    if (st) _localAiPaint(st);
    _localAiStartPoll();
}

function localAiCancelClick() {
    const shell = localAiShell();
    if (shell) { try { shell.localAiCancel(); } catch (_) { } }
    const st = localAiStatus();
    if (st) _localAiPaint(st);
    _localAiStartPoll();
}

function localAiActivateClick(on) {
    _localAiActivate(!!on);
    const st = localAiStatus();
    if (st) _localAiPaint(st);
    _localAiRenderCard();
}

function localAiRemoveClick() {
    _localAiRemove();
    _localAiActivate(false);
    const st = localAiStatus();
    if (st) _localAiPaint(st);
    _localAiRenderCard();
}

/**
 * The Settings card (AI tab): the same six states as one compact row, so the household can
 * download, switch or delete the model without waiting for a first-boot dialog.
 */
function _localAiRenderCard() {
    const host = document.getElementById('local-ai-card-body');
    if (!host) return;
    if (!localAiShell()) { host.innerHTML = ''; return; }
    const st = localAiStatus();
    if (!st) { host.innerHTML = ''; return; }
    const state = _localAiState(st);
    const sizeMb = String(st.sizeMb || 530);
    let body = '';
    let actions = '';
    if (state === 'offer') {
        body = escapeHtml(t('local_ai.hint', { mb: sizeMb }));
        actions = `<button type="button" class="btn btn-primary btn-small" onclick="localAiDialogOpen()">`
            + `<span aria-hidden="true">📥</span> ${escapeHtml(t('local_ai.download', { mb: sizeMb }))}</button>`;
    } else if (state === 'downloading') {
        const pct = Math.max(0, Math.min(100, Number(st.progress || 0)));
        body = `<div class="local-ai-progress" role="progressbar" aria-valuenow="${pct}" aria-valuemin="0" aria-valuemax="100">
            <span style="width:${pct}%"></span></div>
            <p class="local-ai-note">${escapeHtml(t('local_ai.downloading', {
                done: _localAiBytesText(st.bytes), total: _localAiBytesText(st.totalBytes),
            }))}</p>`;
        actions = `<button type="button" class="btn btn-secondary btn-small" onclick="localAiDialogOpen()">${escapeHtml(t('local_ai.show'))}</button>`;
    } else if (state === 'installed') {
        body = escapeHtml(t('local_ai.inactive'));
        actions = `<button type="button" class="btn btn-primary btn-small" onclick="localAiActivateClick(true)">${escapeHtml(t('local_ai.activate'))}</button>`
            + `<button type="button" class="btn btn-secondary btn-small" onclick="localAiRemoveClick()">${escapeHtml(t('local_ai.remove'))}</button>`;
    } else if (state === 'active') {
        body = `✅ ${escapeHtml(t('local_ai.active'))}`;
        actions = `<button type="button" class="btn btn-secondary btn-small" onclick="localAiActivateClick(false)">${escapeHtml(t('local_ai.gemini'))}</button>`
            + `<button type="button" class="btn btn-secondary btn-small" onclick="localAiRemoveClick()">${escapeHtml(t('local_ai.remove'))}</button>`;
    } else if (state === 'error') {
        body = escapeHtml(t('local_ai.error', { reason: st.error || '' }));
        actions = `<button type="button" class="btn btn-primary btn-small" onclick="localAiDialogOpen()">${escapeHtml(t('local_ai.retry'))}</button>`;
    } else {
        body = escapeHtml(_localAiUnsupportedText(st));
    }
    host.innerHTML = `<p class="settings-hint">${body}</p><div class="local-ai-card-actions">${actions}</div>`;
}

/**
 * The AI step of the first-run wizard on the phone.
 *
 * That step asks for a Google API key — the right question on a server, the wrong one on a
 * phone that can run the model itself. When the shell says the phone can, the step leads
 * with «il tuo telefono può farlo da solo»: one button, no key, nothing to paste.
 */
function _setupLocalAiBlock() {
    if (!localAiShell()) return '';
    const st = localAiStatus();
    if (!st || st.supported !== true) return '';
    if (st.installed && st.active) {
        return `<div class="setup-local-ai is-ready">`
            + `<p class="setup-local-ai-title">📱 ${escapeHtml(t('local_ai.title'))}</p>`
            + `<p class="setup-local-ai-text">✅ ${escapeHtml(t('local_ai.active'))}</p></div>`;
    }
    const sizeMb = String(st.sizeMb || 530);
    return `<div class="setup-local-ai">`
        + `<p class="setup-local-ai-title">📱 ${escapeHtml(t('local_ai.wow_title'))}</p>`
        + `<p class="setup-local-ai-text">${escapeHtml(t('local_ai.wow_body'))}</p>`
        + `<button type="button" class="btn btn-primary" onclick="localAiDialogOpen()">`
        + `<span aria-hidden="true">📥</span> ${escapeHtml(t('local_ai.download', { mb: sizeMb }))}</button>`
        + `</div>`;
}

/**
 * First boot, once: offer the phone's own AI.
 *
 * Asked only where it can work (`supported`), only when nothing else answers (no Gemini
 * key, no local model) and only once — the answer «non ora» is remembered. A model that is
 * already downloaded but not active opens the dialog with the one button that activates it,
 * which is not a question.
 *
 * On the Android app the shell asks the same question on its boot surface, before this
 * module exists (v2.7.2): its status then carries `asked: true` and the page stands down.
 */
function localAiOfferOnBoot() {
    if (!localAiShell()) return;
    const st = localAiStatus();
    if (!st || st.supported !== true) return;
    // The setup wizard is already asking about the AI in its own step.
    const wizard = document.getElementById('setup-wizard');
    if (wizard && wizard.style.display !== 'none') return;
    // A modal already on screen (the donation question, an alert) wins: two dialogs at
    // once is not a welcome. The offer comes back at the next boot.
    const busy = Array.from(document.querySelectorAll('.modal-overlay')).some((el) =>
        el.id !== 'local-ai-overlay' && el.getClientRects().length > 0);
    if (busy) return;
    if (st.downloading || (st.installed && !st.active)) { localAiDialogOpen(); return; }
    if (st.installed) return;
    // The shell's own boot surface asked this install before the payload even existed
    // (v2.7.2, `status().asked`): the same question twice in one boot is not a welcome.
    if (st.asked) return;
    if (typeof _geminiAvailable !== 'undefined' && _geminiAvailable) return;
    let seen = false;
    try { seen = localStorage.getItem('evershelf_local_ai_offered') === '1'; } catch (_) { }
    if (seen) return;
    try { localStorage.setItem('evershelf_local_ai_offered', '1'); } catch (_) { }
    localAiDialogOpen();
}



