// node scripts/check-standalone-notify.mjs — no Android SDK, no emulator, no device.
//
// Locks the two features v2.8.2 added to the standalone shell, which the CI cannot compile
// (no Android toolchain on the runner) and which the household cannot test without a phone:
//
//   1. **the phone speaks** — the shell hosts TTS with the names the payload already uses for
//      the kiosk (`speak`, `stopSpeech`, `isTtsReady`, plus `window._kioskTtsDone/_kioskTtsError`),
//      picks a female voice when the engine marks one, and speaks in the HOUSEHOLD's language;
//   2. **the phone notifies** — a local digest (AlarmManager + DigestReceiver), ON by default
//      (`getBoolean(KEY_ENABLED, true)`), `POST_NOTIFICATIONS` requested on the first page load
//      and switchable in Settings through `assets/js/core/local_notify.js`.
//
// It reads the Kotlin, the manifest, the resources and the JS, cross-checks the names one side
// calls against the names the other side declares, and runs the JS card against a fake bridge.
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';

const root = new URL('..', import.meta.url);
const read = (rel) => readFileSync(new URL(rel, root), 'utf8');

const kt = 'evershelf-standalone/app/src/main/kotlin/it/dadaloop/evershelf/standalone/';
const res = 'evershelf-standalone/app/src/main/res/';

const activity = read(kt + 'StandaloneActivity.kt');
const bridge = read(kt + 'StandaloneBridge.kt');
const notify = read(kt + 'LocalNotifications.kt');
const manifest = read('evershelf-standalone/app/src/main/AndroidManifest.xml');
const indexHtml = read('index.html');
const appJs = read('assets/js/app.js');
const notifyJs = read('assets/js/core/local_notify.js');

const LOCALES = ['values', 'values-it', 'values-de', 'values-fr', 'values-es', 'values-zh', 'values-pt'];

// ── 1. The manifest: the permission and the receiver ──────────────────────────
assert.match(manifest, /<uses-permission android:name="android\.permission\.POST_NOTIFICATIONS" \/>/,
    'Android 13+ will not post a notification without POST_NOTIFICATIONS declared');
{
    const receiver = manifest.match(/<receiver\s+android:name="\.DigestReceiver"[\s\S]*?\/>/);
    assert.ok(receiver, '.DigestReceiver must be registered or the alarm has nowhere to fire');
    assert.match(receiver[0], /android:exported="false"/,
        'the digest receiver is ours alone: no other app may fire it');
}

// ── 2. Every string the shell asks for exists in all 7 locales ────────────────
{
    const used = new Set([...notify.matchAll(/R\.string\.(\w+)/g)].map((m) => m[1]));
    assert.ok(used.size >= 5, 'the digest is read out of localised resources, not hardcoded');
    assert.ok(used.has('notif_channel_name') && used.has('notif_enabled_body'),
        'the channel name and the «notifications are on» body are strings');
    // `app_name` is not localised (the launcher keeps one name); everything the digest SAYS is.
    const localised = [...used].filter((k) => k !== 'app_name');
    assert.ok(used.has('app_name'), 'the digest title is the app name');
    assert.ok(read(res + 'values/strings.xml').includes('<string name="app_name">'));
    for (const dir of LOCALES) {
        const xml = read(res + dir + '/strings.xml');
        for (const key of localised) {
            assert.ok(xml.includes(`<string name="${key}">`),
                `${dir}/strings.xml is missing ${key}: the phone would throw on a missing resource`);
        }
    }
    // The counters are placeholders, never interpolated by hand.
    for (const key of ['notif_body_expired', 'notif_body_expiring', 'notif_body_shopping']) {
        for (const dir of LOCALES) {
            const xml = read(res + dir + '/strings.xml');
            const line = xml.split('\n').find((l) => l.includes(`name="${key}"`));
            assert.match(line, /%1\$d/, `${dir} ${key} must carry the %1$d counter`);
        }
    }
}

// ── 3. LocalNotifications: on by default, configurable, no exact alarm ────────
assert.match(notify, /fun isEnabled\(\): Boolean = prefs\.getBoolean\(KEY_ENABLED, true\)/,
    'a fresh install is ON: the household said so, and Settings is where it says no');
assert.match(notify, /fun setEnabled\(on: Boolean\)/, 'the switch has to exist');
assert.match(notify, /cancelSchedule\(\)[\s\S]{0,200}cancel\(NOTIF_ID\)/,
    'turning it off cancels the alarm AND removes the notification already on screen');
assert.match(notify, /android\.Manifest\.permission\.POST_NOTIFICATIONS/,
    'the shell checks the very permission it declares');
assert.match(notify, /Build\.VERSION\.SDK_INT < Build\.VERSION_CODES\.TIRAMISU/, '…only from Android 13');
assert.doesNotMatch(manifest, /SCHEDULE_EXACT_ALARM/,
    'no exact alarm: a pantry digest within the hour is still the right news (plan P3-T2)');
assert.doesNotMatch(notify, /setExact(AndAllowWhileIdle)?\(/,
    'the alarm must stay inexact — an exact one needs a permission the household would have to grant');
assert.match(notify, /setInexactRepeating\(/, 'the alarm is inexact and repeating');
assert.match(notify, /class DigestReceiver : BroadcastReceiver\(\)/, 'the alarm needs a receiver');
assert.match(notify, /Channels?|CHANNEL_ID/, 'a channel is what Android 8+ posts through');
assert.match(notify, /fun notifyIfNeeded\(force: Boolean = false\): Boolean/,
    'the same check runs from the alarm, the boot catch-up and the Settings «Prova»');
assert.match(notify, /select .*shopping_list|SELECT COUNT\(\*\) FROM shopping_list/,
    'the digest counts the shopping list too');
assert.match(notify, /StandaloneActivity\.KEY_LANG/,
    'the notification speaks the household language, not the phone locale');

// ── 4. The bridge exposes what the JS calls ───────────────────────────────────
{
    const declared = new Set([...bridge.matchAll(/fun (\w+)\(/g)].map((m) => m[1]));
    const jsCalls = new Set([...notifyJs.matchAll(/shell\.(\w+)\(/g)].map((m) => m[1]));
    assert.ok(jsCalls.size >= 3, 'the card talks to the shell, not to a remote');
    for (const name of jsCalls) {
        assert.ok(declared.has(name),
            `local_notify.js calls _standaloneBridge.${name}() but StandaloneBridge has no such method`);
    }
    for (const name of ['speak', 'stopSpeech', 'stop', 'isTtsReady']) {
        assert.ok(declared.has(name), `the JS TTS bridge looks for ${name}()`);
    }
    for (const name of ['notificationsStatus', 'setNotificationsEnabled', 'requestNotificationPermission', 'testNotification']) {
        assert.ok(declared.has(name), `the notification card needs ${name}()`);
    }
    // The counts the card previews are the ones the notification will say.
    for (const key of ['expired', 'expiring', 'shopping', 'permission', 'enabled']) {
        assert.ok(notify.includes(`put("${key}"`), `status() must publish ${key}`);
    }
}

// ── 4b. The alarm PendingIntent is nullable, and Kotlin does not forgive ──────
// `alarmIntent(flags)` returns `PendingIntent?` (cancelSchedule asks it with FLAG_NO_CREATE
// and expects null), so every call site has to prove it is not null before a system API
// takes it. 2.8.2 shipped `alarmIntent(...)` straight into setInexactRepeating(): the APK
// job of `build-standalone.yml` failed on `Argomento type mismatch: actual type is
// 'PendingIntent?', but 'PendingIntent' was expected` and the phone got no build at all —
// a JS-only check could not see it, this one can.
{
    const lines = notify.split('\n');
    const bad = [];
    lines.forEach((line, i) => {
        const code = line.trim();
        if (code.startsWith('//') || code.startsWith('*')) return;
        if (!line.includes('alarmIntent(') || line.includes('fun alarmIntent(')) return;
        if (!/(\?:|!=\s*null|==\s*null)/.test(line)) bad.push(`${i + 1}: ${code}`);
    });
    assert.deepEqual(bad, [],
        `alarmIntent() may answer null and this call hands it to a system API unchecked: ${bad.join(' | ')}`);
}

// ── 5. The activity: TTS at boot, permission at the first page load ───────────
assert.match(activity, /tts = TextToSpeech\(this\)/, 'the shell hosts its own TTS engine');
assert.match(activity, /initTts\(\)/, 'and starts it');
assert.match(activity, /fun pickFemaleVoice\(/, 'the household asked for a female voice');
assert.match(activity, /haystack\.contains\("female"\)/, 'only an engine that marks a voice can be trusted');
assert.match(activity, /fun ttsLocale\(\): Locale/, 'the voice speaks the household language');
assert.match(activity, /_kioskTtsDone/, 'the payload listens on the kiosk globals: the contract is shared');
assert.match(activity, /_kioskTtsError/);
assert.match(activity, /TTS_UTTERANCE = "standalone_tts"/,
    'the utterance id the JS hears back in _kioskTtsDone/_kioskTtsError');
assert.match(activity, /tts\?\.shutdown\(\)/, 'a leaked engine keeps the audio focus');
assert.match(activity, /ensureNotificationsBoot\(\)/,
    'notifications are armed when the page loads, not when somebody opens Settings');
assert.match(activity, /NOTIFICATION_PERMISSION_REQUEST/);
assert.match(activity, /_standaloneNotifyChanged/,
    'the Settings card is told when the permission dialog is answered');
assert.match(activity, /if \(requestCode == MEDIA_PERMISSION_REQUEST\)/, 'the camera branch stays first');
{
    // The two branches must not swallow each other.
    const media = activity.indexOf('requestCode == MEDIA_PERMISSION_REQUEST');
    const notifBranch = activity.indexOf('requestCode == NOTIFICATION_PERMISSION_REQUEST');
    assert.ok(media !== -1 && notifBranch !== -1 && media < notifBranch,
        'the notification answer is handled after the media one, in its own branch');
}

// ── 6. index.html: the card is phone-only, the module always loads ─────────────
assert.match(indexHtml, /<script src="assets\/js\/core\/local_notify\.js\?v=/,
    'the card needs its module (and the ?v= stamp to bust the cache)');
assert.match(indexHtml, /id="local-notify-card"[^>]*data-standalone-only|data-standalone-only[^>]*id="local-notify-card"/,
    'a browser has Web Push: the phone card is hidden outside the shell');
assert.match(indexHtml, /id="local-notify-card-body"/, 'and it has somewhere to render');
for (const key of ['settings.local_notify.title', 'settings.local_notify.hint']) {
    assert.ok(indexHtml.includes(`data-i18n="${key}"`), `index.html must carry data-i18n="${key}"`);
}
assert.match(appJs, /_localNotifyRenderCard\(\)/,
    'the card is repainted with the rest of the settings screen');

// ── 7. The JS card, run against a fake bridge ─────────────────────────────────
/** A tiny DOM: one host element and the paragraphs the module appends to it. */
function cardContext(status, bridgeExtra = {}) {
    const host = {
        innerHTML: '',
        children: [],
        appendChild(node) { this.children.push(node); },
    };
    const shell = {
        _status: { ...status },
        calls: [],
        notificationsStatus() { return JSON.stringify(this._status); },
        setNotificationsEnabled(on) {
            this.calls.push(['setEnabled', on]);
            this._status.enabled = !!on;
            return true;
        },
        requestNotificationPermission() { this.calls.push(['askPermission']); },
        testNotification() { this.calls.push(['test']); return this._testResult !== false; },
        _testResult: true,
        ...bridgeExtra,
    };
    const document = {
        getElementById: (id) => (id === 'local-notify-card-body' ? host : null),
        createElement: (tag) => ({ tag, className: '', textContent: '', pushed: true }),
    };
    const window = {};
    const ctx = {
        document,
        window,
        _standaloneBridge: shell,
        escapeHtml: (s) => String(s),
        t: (key, params) => (params ? `${key}(${JSON.stringify(params)})` : key),
        console,
    };
    runInNewContext(notifyJs, ctx);
    return { ctx, shell, host, window };
}

const ON = { supported: true, enabled: true, permission: true, scheduled: true,
    expired: 2, expiring: 1, shopping: 3, lastAt: 0 };

{
    // The card exists and paints: switch on, the three counters, the «Prova» button.
    const t = cardContext(ON);
    t.ctx._localNotifyRenderCard();
    assert.match(t.host.innerHTML, /id="setting-local-notify-enabled"[\s\S]*checked/,
        'on by default means a CHECKED switch, not one the household has to find');
    assert.ok(t.host.innerHTML.includes('settings.local_notify.count_expired({"n":2})'), 'expired are shown');
    assert.ok(t.host.innerHTML.includes('settings.local_notify.count_expiring({"n":1})'), 'expiring are shown');
    assert.ok(t.host.innerHTML.includes('settings.local_notify.count_shopping({"n":3})'), 'the list is shown');
    assert.ok(t.host.innerHTML.includes('onclick="localNotifyTest()"'), 'and it can be tried on the spot');
    assert.ok(!t.host.innerHTML.includes('settings.local_notify.permission_missing'));
}
{
    // The switch writes the shell's preference and repaints from the shell's answer.
    const t = cardContext(ON);
    t.ctx.localNotifySetEnabled(false);
    assert.deepEqual(t.shell.calls, [['setEnabled', false]]);
    assert.ok(t.host.innerHTML.includes('settings.local_notify.off_hint'),
        'off is explained, not left as a dead switch');
    assert.ok(!/id="setting-local-notify-enabled"[^>]*\schecked/.test(t.host.innerHTML),
        'and the switch is no longer checked');
}
{
    // Android 13+ said no: the card asks again and says why the phone is silent.
    const t = cardContext({ ...ON, permission: false });
    t.ctx._localNotifyRenderCard();
    assert.ok(t.host.innerHTML.includes('settings.local_notify.permission_missing'));
    assert.ok(t.host.innerHTML.includes('onclick="localNotifyAskPermission()"'));
    t.ctx.localNotifyAskPermission();
    assert.deepEqual(t.shell.calls, [['askPermission']]);
}
{
    // «Prova» posts the digest now; with nothing to report it says so instead of lying.
    const t = cardContext(ON);
    t.ctx.localNotifyTest();
    assert.deepEqual(t.shell.calls, [['test']]);
    assert.equal(t.host.children.length, 0, 'posted: no note needed');
    const empty = cardContext({ ...ON, expired: 0, expiring: 0, shopping: 0 });
    empty.shell._testResult = false;
    empty.ctx.localNotifyTest();
    assert.equal(empty.host.children.length, 1, 'nothing to say is an answer too');
    assert.equal(empty.host.children[0].textContent, 'settings.local_notify.nothing');
}
{
    // A phone with an empty pantry: no counters, one honest line.
    const t = cardContext({ ...ON, expired: 0, expiring: 0, shopping: 0 });
    t.ctx._localNotifyRenderCard();
    assert.ok(t.host.innerHTML.includes('settings.local_notify.nothing'));
}
{
    // The shell calls back when the permission dialog is answered.
    const t = cardContext({ ...ON, permission: false });
    assert.equal(typeof t.window._standaloneNotifyChanged, 'function',
        'StandaloneActivity calls window._standaloneNotifyChanged()');
    t.window._standaloneNotifyChanged();
    assert.ok(t.host.innerHTML.includes('settings.local_notify.permission_missing'),
        'the callback repaints the card');
}
{
    // In a browser there is no bridge: nothing renders and nothing throws.
    const host = { innerHTML: 'x', children: [], appendChild() {} };
    const ctx = {
        document: { getElementById: () => host, createElement: () => ({}) },
        window: {},
        escapeHtml: (s) => String(s),
        t: (key) => key,
        console,
    };
    runInNewContext(notifyJs, ctx);
    assert.equal(ctx.localNotifyAvailable(), false, 'a browser page has no shell bridge');
    ctx._localNotifyRenderCard();
    assert.equal(host.innerHTML, '', 'and the card stays empty instead of throwing');
    assert.equal(ctx.localNotifyStatus(), null);
    ctx.localNotifySetEnabled(true);   // must not throw
    ctx.localNotifyAskPermission();
    ctx.localNotifyTest();
}

console.log('check-standalone-notify: OK');
