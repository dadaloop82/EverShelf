/**
 * EverShelf core — the phone's own notifications (v2.8.2), the browser half of
 * `LocalNotifications.kt`.
 *
 * The standalone app is its own server, so it has no Web Push (`sw.js` is blocked in the
 * WebView and nothing could reach a phone that serves itself). The Android shell posts the
 * pantry digest instead: expired goods, goods expiring within three days, the shopping list.
 * Three rules this file exists to keep:
 *
 *  1. **On by default.** `status().enabled` is `true` on a fresh install; the card is the
 *     place to say no, not the place to say yes.
 *  2. **One question.** Android 13+ wants `POST_NOTIFICATIONS`: the shell asks it on the
 *     first boot, and this card shows the answer with the button to ask again.
 *  3. **What the notification will say is on screen** — the same counters the Home banner
 *     shows, so the preview is not a promise the phone then breaks.
 *
 * Every function is a no-op in a browser (there is no `_standaloneBridge`).
 */

/** The shell bridge, or null when this is the web app. */
function localNotifyShell() {
    try {
        if (typeof _standaloneBridge !== 'undefined'
            && typeof _standaloneBridge.notificationsStatus === 'function') {
            return _standaloneBridge;
        }
    } catch (_) { /* no bridge */ }
    return null;
}

function localNotifyAvailable() { return !!localNotifyShell(); }

/** The shell's status object, or null. */
function localNotifyStatus() {
    const shell = localNotifyShell();
    if (!shell) return null;
    try {
        const raw = shell.notificationsStatus();
        const parsed = typeof raw === 'string' ? JSON.parse(raw || '{}') : raw;
        return parsed && typeof parsed === 'object' && parsed.supported ? parsed : null;
    } catch (_) {
        return null;
    }
}

/** One line: what the phone would say right now, from the shell's own counters. */
function _localNotifyDigestText(st) {
    const parts = [];
    const expired = Number(st.expired || 0);
    const expiring = Number(st.expiring || 0);
    const shopping = Number(st.shopping || 0);
    if (expired > 0) parts.push(t('settings.local_notify.count_expired', { n: expired }));
    if (expiring > 0) parts.push(t('settings.local_notify.count_expiring', { n: expiring }));
    if (shopping > 0) parts.push(t('settings.local_notify.count_shopping', { n: shopping }));
    if (!parts.length) return t('settings.local_notify.nothing');
    return parts.join(' · ');
}

/**
 * The Settings card (Aspetto tab, standalone only): the switch, the permission state and a
 * preview of the digest. Rendered on screen — never in a dialog, there is nothing to confirm.
 */
function _localNotifyRenderCard() {
    const host = document.getElementById('local-notify-card-body');
    if (!host) return;
    if (!localNotifyShell()) { host.innerHTML = ''; return; }
    const st = localNotifyStatus();
    if (!st) { host.innerHTML = ''; return; }
    const enabled = st.enabled !== false;
    const allowed = st.permission !== false;
    const digest = _localNotifyDigestText(st);

    let body = '';
    if (!allowed) {
        // The Android 13+ answer: the switch can be on and the notification still blocked.
        body = `<p class="settings-hint">${escapeHtml(t('settings.local_notify.permission_missing'))}</p>`
            + `<div class="local-notify-actions">`
            + `<button type="button" class="btn btn-primary btn-small" onclick="localNotifyAskPermission()">`
            + `${escapeHtml(t('settings.local_notify.allow'))}</button></div>`;
    } else if (enabled) {
        body = `<p class="settings-hint">${escapeHtml(digest)}</p>`
            + `<div class="local-notify-actions">`
            + `<button type="button" class="btn btn-secondary btn-small" onclick="localNotifyTest()">`
            + `${escapeHtml(t('settings.local_notify.test'))}</button></div>`;
    } else {
        body = `<p class="settings-hint">${escapeHtml(t('settings.local_notify.off_hint'))}</p>`;
    }

    host.innerHTML = `<div class="form-group">
            <label class="toggle-row">
                <span>${escapeHtml(t('settings.local_notify.label'))}</span>
                <span class="toggle-switch">
                    <input type="checkbox" id="setting-local-notify-enabled"
                        ${enabled ? 'checked' : ''} onchange="localNotifySetEnabled(this.checked)">
                    <span class="toggle-slider"></span>
                </span>
            </label>
        </div>${body}`;
}

/** The switch: writes the shell's preference, then repaints from the shell's answer. */
function localNotifySetEnabled(on) {
    const shell = localNotifyShell();
    if (!shell) return;
    try { shell.setNotificationsEnabled(!!on); } catch (_) { /* silent */ }
    _localNotifyRenderCard();
}

/** «Consenti»: the Android 13+ permission dialog. The shell calls back when answered. */
function localNotifyAskPermission() {
    const shell = localNotifyShell();
    if (!shell) return;
    try { shell.requestNotificationPermission(); } catch (_) { /* silent */ }
}

/** «Prova»: the digest now, whatever the dedupe says. */
function localNotifyTest() {
    const shell = localNotifyShell();
    if (!shell) return;
    let posted = false;
    try { posted = shell.testNotification() !== false; } catch (_) { /* silent */ }
    if (posted) { _localNotifyRenderCard(); return; }
    // Nothing to report: the phone has no news, which is an answer too.
    const host = document.getElementById('local-notify-card-body');
    if (!host) return;
    const st = localNotifyStatus();
    if (st && st.permission !== false) {
        const note = document.createElement('p');
        note.className = 'settings-hint';
        note.textContent = t('settings.local_notify.nothing');
        host.appendChild(note);
    }
}

/**
 * The shell calls this when the permission dialog is answered
 * (`StandaloneActivity.onRequestPermissionsResult` → `window._standaloneNotifyChanged`).
 */
function _localNotifyChanged() {
    _localNotifyRenderCard();
}

window._standaloneNotifyChanged = _localNotifyChanged;

