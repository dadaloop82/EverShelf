import org.jetbrains.kotlin.gradle.dsl.JvmTarget

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

android {
    namespace = "it.dadaloop.evershelf.standalone"
    compileSdk = 35

    defaultConfig {
        applicationId = "it.dadaloop.evershelf.standalone"
        // D3: Android 9+. Health Connect needs 9+, and 32-bit phones are not a target.
        minSdk = 28
        targetSdk = 35
        versionCode = 1
        versionName = "0.1.0-poc"
    }

    buildTypes {
        debug {
            // D2: the debug build lives next to the real app on the same phone.
            applicationIdSuffix = ".dev"
            isMinifyEnabled = false
        }
        release {
            isMinifyEnabled = false
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    packaging {
        jniLibs {
            // D5: the PHP binary has to be a real executable file on disk. Android 10+
            // refuses exec() on anything inside the app home directory (W^X), so the only
            // place left is applicationInfo.nativeLibraryDir — which only gets populated
            // when the installer unpacks the libraries (legacy packaging).
            useLegacyPackaging = true
        }
    }
}

kotlin {
    compilerOptions {
        jvmTarget.set(JvmTarget.JVM_17)
    }
}

// P0-T2 ships no dependency on purpose: the probe is framework-only so that the only
// unknown in the build is the PHP binary itself. P2-T1 brings the kiosk stack
// (appcompat / material / webkit / viewBinding).
dependencies {
}
