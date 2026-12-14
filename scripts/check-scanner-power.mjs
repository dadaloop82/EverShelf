import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const src = fs.readFileSync(new URL('../assets/js/core/scanner_power.js', import.meta.url), 'utf8');
const ctx = { console, Math, Object, Date, setTimeout, clearTimeout };
ctx.globalThis = ctx;
vm.runInNewContext(src, ctx);

const {
    SCAN_POWER_PROFILES,
    resolveScanPowerProfile,
    buildCameraConstraintFallbacks,
    createScanScheduler,
} = ctx;

// 1. Profile resolution
assert.equal(resolveScanPowerProfile({ isMobile: true }).name, 'phone');
assert.equal(resolveScanPowerProfile({ isMobile: false }).name, 'desktop');
assert.equal(resolveScanPowerProfile({ isKiosk: true, isMobile: true }).name, 'kiosk');
assert.equal(resolveScanPowerProfile({ isMobile: true, lowBattery: true }).name, 'eco');
assert.equal(resolveScanPowerProfile({ isMobile: true, override: 'desktop' }).name, 'desktop');

const reduced = resolveScanPowerProfile({ isMobile: true, reducedMotion: true });
assert.equal(reduced.active.cloudFps, 0);
assert.equal(reduced.relaxed.cloudFps, 0);

// 2. Camera constraint fallbacks (soft ideal frameRate, no hard max)
const fallbacks = buildCameraConstraintFallbacks(SCAN_POWER_PROFILES.phone, { facingMode: 'environment' });
assert.equal(fallbacks.length, 3);
assert.equal(fallbacks[0].video.width.ideal, 1280);
assert.equal(fallbacks[0].video.height.ideal, 720);
assert.equal(fallbacks[0].video.frameRate.ideal, 15);
assert.equal(fallbacks[0].video.frameRate.max, undefined);
assert.equal(fallbacks[1].video.frameRate, undefined);
assert.deepEqual({ ...fallbacks[2].video }, { facingMode: 'environment' });

// 3. Orthogonal uiPaused + tabHidden state machine (never unpauses behind a modal)
{
    let clock = 1000;
    let nextFn = null;
    let ticks = 0;
    const sched = createScanScheduler(SCAN_POWER_PROFILES.phone, {
        now: () => clock,
        setTimer: (fn) => { nextFn = fn; return 1; },
        clearTimer: () => { nextFn = null; },
        onTick: () => { ticks++; },
    });
    sched.start();
    assert.equal(sched.getState().hasTimer, true);

    // Open modal (uiPaused = true) -> timer stops immediately
    sched.setUiPaused(true);
    assert.equal(sched.getState().hasTimer, false);
    assert.equal(sched.isBlocked(), true);

    // Background tab, then return to foreground while modal is STILL open -> MUST stay blocked!
    sched.setTabHidden(true);
    sched.setTabHidden(false);
    assert.equal(sched.isBlocked(), true);
    assert.equal(sched.getState().hasTimer, false);

    // Close modal -> resumes cleanly
    sched.setUiPaused(false);
    assert.equal(sched.isBlocked(), false);
    assert.equal(sched.getState().hasTimer, true);
    await nextFn();
    assert.equal(ticks, 1);
    sched.stop();
}

// 4. Adaptive active -> relaxed -> active cadence & per-task throttling
{
    let clock = 1000;
    const sched = createScanScheduler(SCAN_POWER_PROFILES.phone, {
        now: () => clock,
        setTimer: () => 1,
        clearTimer: () => {},
    });
    sched.start();
    assert.equal(sched.isRelaxed(clock), false);
    assert.equal(sched.shouldRun('zbar', clock), true);
    assert.equal(sched.shouldRun('zbar', clock + 100), false); // < 220ms
    assert.equal(sched.shouldRun('zbar', clock + 225), true);

    // After 10s idle -> relaxed band (zbar gap becomes 500ms)
    clock += 11000;
    assert.equal(sched.isRelaxed(clock), true);
    assert.equal(sched.shouldRun('zbar', clock), true);
    assert.equal(sched.shouldRun('zbar', clock + 300), false); // < 500ms in relaxed
    assert.equal(sched.shouldRun('zbar', clock + 510), true);

    // Activity snaps back to active
    sched.markActivity();
    assert.equal(sched.isRelaxed(clock), false);
    sched.stop();
}

// 5. Idle sleep triggers cleanly after idleSleepMs (and disabled on kiosk)
{
    let clock = 0;
    let slept = 0;
    let nextFn = null;
    const sched = createScanScheduler(SCAN_POWER_PROFILES.phone, {
        now: () => clock,
        setTimer: (fn) => { nextFn = fn; return 1; },
        clearTimer: () => { nextFn = null; },
        onTick: () => {},
        onIdleSleep: () => { slept++; },
    });
    sched.start();
    clock = 95000;
    await nextFn();
    assert.equal(slept, 1);
    assert.equal(sched.getState().running, false);

    // Kiosk never sleeps
    let kioskSlept = 0;
    let kioskFn = null;
    const kSched = createScanScheduler(SCAN_POWER_PROFILES.kiosk, {
        now: () => clock,
        setTimer: (fn) => { kioskFn = fn; return 1; },
        clearTimer: () => { kioskFn = null; },
        onTick: () => {},
        onIdleSleep: () => { kioskSlept++; },
    });
    kSched.start();
    clock = 999999;
    await kioskFn();
    assert.equal(kioskSlept, 0);
    assert.equal(kSched.getState().running, true);
    kSched.stop();
}

console.log('PASS: all scanner power profile, constraint fallback & scheduler checks passed.');
