/**
 * EverShelf — Modular Scanner Power & Cadence Controller.
 *
 * Zero-DOM core module shared by the main pantry/medicine scanner (`app.js`)
 * and the Mealie catalog barcode scanner (`assets/js/recipes/catalog.js`).
 *
 * Design goals:
 *   - Data-driven device profiles (`phone`, `desktop`, `kiosk`, `eco`).
 *   - Two-stage adaptive cadence: crisp decoding while actively aiming, then
 *     stepping down automatically after `relaxAfterMs` of idle time.
 *   - Orthogonal `uiPaused` vs `tabHidden` state machine so returning from a
 *     background tab never unpauses scanning behind an open confirmation modal.
 *   - Progressive `getUserMedia` constraint fallbacks using soft `ideal`
 *     frame rates (avoids `OverconstrainedError` on Android WebView / iOS).
 */
(function (root) {
    'use strict';

    const SCAN_POWER_PROFILES = Object.freeze({
        phone: Object.freeze({
            name: 'phone',
            camera: Object.freeze({ width: 1280, height: 720, frameRate: 15 }),
            active: Object.freeze({
                tickMs: 95,
                nativeMs: 100,
                zbarMs: 220,
                zbarCropMs: 450,
                scoutMs: 300,
                cloudFps: 18,
            }),
            relaxed: Object.freeze({
                tickMs: 220,
                nativeMs: 250,
                zbarMs: 500,
                zbarCropMs: 900,
                scoutMs: 600,
                cloudFps: 10,
            }),
            relaxAfterMs: 10000,
            idleSleepMs: 90000,
            ocr: Object.freeze({
                delayNativeMs: 5000,
                delayNoNativeMs: 2200,
                baseBackoffMs: 4000,
                maxMisses: 6,
            }),
        }),
        desktop: Object.freeze({
            name: 'desktop',
            camera: Object.freeze({ width: 1280, height: 720, frameRate: 15 }),
            active: Object.freeze({
                tickMs: 95,
                nativeMs: 100,
                zbarMs: 200,
                zbarCropMs: 400,
                scoutMs: 250,
                cloudFps: 20,
            }),
            relaxed: Object.freeze({
                tickMs: 200,
                nativeMs: 220,
                zbarMs: 450,
                zbarCropMs: 850,
                scoutMs: 500,
                cloudFps: 12,
            }),
            relaxAfterMs: 12000,
            idleSleepMs: 120000,
            ocr: Object.freeze({
                delayNativeMs: 5000,
                delayNoNativeMs: 2200,
                baseBackoffMs: 3500,
                maxMisses: 6,
            }),
        }),
        kiosk: Object.freeze({
            name: 'kiosk',
            camera: Object.freeze({ width: 1280, height: 720, frameRate: 12 }),
            active: Object.freeze({
                tickMs: 140,
                nativeMs: 150,
                zbarMs: 300,
                zbarCropMs: 600,
                scoutMs: 400,
                cloudFps: 12,
            }),
            relaxed: Object.freeze({
                tickMs: 240,
                nativeMs: 250,
                zbarMs: 500,
                zbarCropMs: 1000,
                scoutMs: 700,
                cloudFps: 8,
            }),
            relaxAfterMs: 15000,
            idleSleepMs: 0, // always-on wall kiosk never auto-sleeps camera
            ocr: Object.freeze({
                delayNativeMs: 999999999,
                delayNoNativeMs: 999999999,
                baseBackoffMs: 10000,
                maxMisses: 0,
            }),
        }),
        eco: Object.freeze({
            name: 'eco',
            camera: Object.freeze({ width: 1280, height: 720, frameRate: 12 }),
            active: Object.freeze({
                tickMs: 140,
                nativeMs: 160,
                zbarMs: 350,
                zbarCropMs: 700,
                scoutMs: 500,
                cloudFps: 10,
            }),
            relaxed: Object.freeze({
                tickMs: 280,
                nativeMs: 320,
                zbarMs: 650,
                zbarCropMs: 1200,
                scoutMs: 900,
                cloudFps: 0,
            }),
            relaxAfterMs: 7000,
            idleSleepMs: 60000,
            ocr: Object.freeze({
                delayNativeMs: 7000,
                delayNoNativeMs: 3000,
                baseBackoffMs: 5000,
                maxMisses: 4,
            }),
        }),
    });

    function resolveScanPowerProfile(opts) {
        const o = opts || {};
        let base;
        if (o.override && SCAN_POWER_PROFILES[o.override]) {
            base = SCAN_POWER_PROFILES[o.override];
        } else if (o.isKiosk) {
            base = SCAN_POWER_PROFILES.kiosk;
        } else if (o.lowBattery) {
            base = SCAN_POWER_PROFILES.eco;
        } else if (o.isMobile) {
            base = SCAN_POWER_PROFILES.phone;
        } else {
            base = SCAN_POWER_PROFILES.desktop;
        }
        if (!o.reducedMotion) return base;
        return Object.freeze({
            ...base,
            active: Object.freeze({ ...base.active, cloudFps: 0 }),
            relaxed: Object.freeze({ ...base.relaxed, cloudFps: 0 }),
        });
    }

    /**
     * Build ordered getUserMedia video constraint fallbacks.
     * Uses soft `ideal` frameRate so WebViews/iOS with fixed-FPS sensors never
     * fail with OverconstrainedError; falls back progressively if needed.
     */
    function buildCameraConstraintFallbacks(profile, opts) {
        const p = profile || SCAN_POWER_PROFILES.phone;
        const o = opts || {};
        const isFront = !!o.isFront;
        const extra = (o.extraVideo && typeof o.extraVideo === 'object') ? o.extraVideo : {};
        const target = {};
        if (o.deviceId) {
            target.deviceId = { exact: o.deviceId };
        } else if (o.facingMode) {
            target.facingMode = o.facingMode;
        } else {
            target.facingMode = isFront ? 'user' : 'environment';
        }

        const primary = {
            width: { ideal: isFront ? 640 : p.camera.width },
            height: { ideal: isFront ? 480 : p.camera.height },
            frameRate: { ideal: p.camera.frameRate },
            ...extra,
            ...target,
        };
        if (!isFront && primary.focusMode === undefined) {
            primary.focusMode = { ideal: 'continuous' };
        }

        const noFps = {
            width: { ideal: isFront ? 640 : p.camera.width },
            height: { ideal: isFront ? 480 : p.camera.height },
            ...target,
        };
        const minimal = { ...target };
        return [{ video: primary }, { video: noFps }, { video: minimal }];
    }

    /**
     * Stateful adaptive scheduler with orthogonal pause/hidden gates.
     * Injectable `nowFn` / `setTimer` / `clearTimer` make it 100% unit-testable.
     */
    function createScanScheduler(profile, hooks) {
        const p = profile || SCAN_POWER_PROFILES.phone;
        const h = hooks || {};
        const nowFn = typeof h.now === 'function' ? h.now : () => Date.now();
        const setTimer = typeof h.setTimer === 'function' ? h.setTimer : (fn, ms) => setTimeout(fn, ms);
        const clearTimer = typeof h.clearTimer === 'function' ? h.clearTimer : (id) => clearTimeout(id);

        let running = false;
        let uiPaused = false;
        let tabHidden = false;
        let timerId = null;
        let gen = 0;
        let lastActivityAt = nowFn();
        let lastCloudAt = 0;
        const lastTaskAt = Object.create(null);

        function isBlocked() {
            return !running || uiPaused || tabHidden;
        }

        function isRelaxed(now) {
            return p.relaxAfterMs > 0 && (now - lastActivityAt) >= p.relaxAfterMs;
        }

        function currentBand(now) {
            return isRelaxed(now) ? p.relaxed : p.active;
        }

        function clearScheduled() {
            if (timerId !== null) {
                clearTimer(timerId);
                timerId = null;
            }
        }

        function scheduleNext() {
            clearScheduled();
            if (isBlocked()) return;
            const myGen = gen;
            const now = nowFn();
            if (p.idleSleepMs > 0 && (now - lastActivityAt) >= p.idleSleepMs) {
                running = false;
                if (typeof h.onIdleSleep === 'function') h.onIdleSleep();
                return;
            }
            const delay = Math.max(16, currentBand(now).tickMs || 100);
            timerId = setTimer(async () => {
                timerId = null;
                if (myGen !== gen || isBlocked()) return;
                try {
                    if (typeof h.onTick === 'function') {
                        const keepGoing = await h.onTick(nowFn());
                        if (keepGoing === false) {
                            running = false;
                            return;
                        }
                    }
                } finally {
                    if (myGen === gen && !isBlocked()) {
                        scheduleNext();
                    }
                }
            }, delay);
        }

        return {
            profile: p,
            start() {
                gen++;
                running = true;
                lastActivityAt = nowFn();
                lastCloudAt = 0;
                for (const k of Object.keys(lastTaskAt)) delete lastTaskAt[k];
                scheduleNext();
            },
            stop() {
                gen++;
                running = false;
                clearScheduled();
            },
            setUiPaused(paused) {
                const next = !!paused;
                if (next === uiPaused) return;
                uiPaused = next;
                if (uiPaused) {
                    clearScheduled();
                } else if (running && !tabHidden) {
                    lastActivityAt = nowFn();
                    scheduleNext();
                }
            },
            setTabHidden(hidden) {
                const next = !!hidden;
                if (next === tabHidden) return;
                tabHidden = next;
                if (tabHidden) {
                    clearScheduled();
                } else if (running && !uiPaused) {
                    lastActivityAt = nowFn();
                    scheduleNext();
                }
            },
            markActivity() {
                lastActivityAt = nowFn();
            },
            isBlocked,
            isRelaxed(now) {
                return isRelaxed(now != null ? now : nowFn());
            },
            shouldRun(taskName, now) {
                const t = now != null ? now : nowFn();
                const band = currentBand(t);
                const key = taskName + 'Ms';
                const gap = typeof band[key] === 'number' ? band[key] : 0;
                const prev = lastTaskAt[taskName] || 0;
                if (gap <= 0 || (t - prev) >= gap) {
                    lastTaskAt[taskName] = t;
                    return true;
                }
                return false;
            },
            shouldDrawCloud(now) {
                if (isBlocked()) return false;
                const t = now != null ? now : nowFn();
                const fps = currentBand(t).cloudFps || 0;
                if (fps <= 0) return false;
                const gap = Math.floor(1000 / fps);
                if ((t - lastCloudAt) >= gap) {
                    lastCloudAt = t;
                    return true;
                }
                return false;
            },
            getState() {
                return { running, uiPaused, tabHidden, hasTimer: timerId !== null };
            },
        };
    }

    root.SCAN_POWER_PROFILES = SCAN_POWER_PROFILES;
    root.resolveScanPowerProfile = resolveScanPowerProfile;
    root.buildCameraConstraintFallbacks = buildCameraConstraintFallbacks;
    root.createScanScheduler = createScanScheduler;
})(typeof globalThis !== 'undefined' ? globalThis : window);
