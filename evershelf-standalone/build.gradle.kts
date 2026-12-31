// Top-level build file — toolchain deliberately identical to evershelf-kiosk/ (D2 of
// todo/STANDALONE-APP-PLAN.md), so the three Android modules move together.
plugins {
    // Kotlin 2.4 needs AGP ≥ 8.5.2; keep in lockstep with kiosk and health-bridge.
    id("com.android.application") version "8.5.2" apply false
    id("org.jetbrains.kotlin.android") version "2.4.21" apply false
}
