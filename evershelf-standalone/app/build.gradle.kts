import org.jetbrains.kotlin.gradle.dsl.JvmTarget
import java.util.Properties

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

// D19: versionName is the EverShelf version and versionCode is derived from it
// (major*10_000_000 + minor*100_000 + patch*1_000 + 900), never typed by hand.
// CI passes both from dist/payload.zip's payload-version.json:
//   gradle assembleRelease -PstandaloneVersionName=2.5.1 -PstandaloneVersionCode=20501900
val standaloneVersionName: String = (findProperty("standaloneVersionName") as String?) ?: "0.0.0-dev"
val standaloneVersionCode: Int = (findProperty("standaloneVersionCode") as String?)?.toIntOrNull() ?: 1

// Same signing convention as evershelf-kiosk: a git-ignored keystore.properties at the
// project root, or the matching environment variables (CI, from GitHub Secrets). D32:
// the alpha is signed with the *kiosk* keystore — one household keystore, and a
// different applicationId, so kiosk and standalone install side by side.
val keystoreProps = Properties().apply {
    val f = rootProject.file("keystore.properties")
    if (f.isFile) f.inputStream().use { load(it) }
}

fun signingValue(propKey: String, envKey: String): String? =
    keystoreProps.getProperty(propKey) ?: System.getenv(envKey)

val releaseStoreFile = signingValue("storeFile", "STANDALONE_STORE_FILE")

android {
    namespace = "it.dadaloop.evershelf.standalone"
    compileSdk = 35

    defaultConfig {
        applicationId = "it.dadaloop.evershelf.standalone"
        // D3: Android 9+. Health Connect needs 9+, and 32-bit phones are not a target.
        minSdk = 28
        targetSdk = 35
        versionCode = standaloneVersionCode
        versionName = standaloneVersionName
        ndk {
            // The app ships libphp.so (arm64-v8a) and, since v2.7.1, the MediaPipe LLM
            // runtime for the on-device AI. Its AAR carries four ABIs (106 MB unpacked):
            // without this filter the APK would carry an engine for phones we cannot
            // even run the payload on.
            abiFilters += "arm64-v8a"
            // One exception, and it is not a phone: the P0-T2 probe
            // (.github/workflows/standalone-poc.yml) builds a *debug* APK for the
            // x86_64 emulator by staging libphp.so into src/main/jniLibs/x86_64.
            // When that directory exists the emulator ABI has to stay in the APK,
            // or the probe ships no PHP at all. A release build never stages it.
            if (file("src/main/jniLibs/x86_64").isDirectory) {
                abiFilters += "x86_64"
            }
        }
    }

    signingConfigs {
        create("release") {
            if (releaseStoreFile != null) {
                storeFile = rootProject.file(releaseStoreFile)
                storePassword = signingValue("storePassword", "STANDALONE_STORE_PASSWORD")
                keyAlias = signingValue("keyAlias", "STANDALONE_KEY_ALIAS")
                keyPassword = signingValue("keyPassword", "STANDALONE_KEY_PASSWORD")
            }
        }
    }

    buildTypes {
        debug {
            // D2: the debug build lives next to the real app on the same phone.
            applicationIdSuffix = ".dev"
            isMinifyEnabled = false
        }
        release {
            isMinifyEnabled = false
            if (releaseStoreFile != null) {
                signingConfig = signingConfigs.getByName("release")
            }
        }
    }

    sourceSets {
        // The P0-T2 probe (PhpProbe + ProbeActivity) is a debug-only component, see
        // app/src/debug/AndroidManifest.xml: a release APK must not ship it. AGP already
        // maps src/debug/kotlin, this keeps the intent explicit if the convention changes.
        getByName("debug") {
            java.srcDir("src/debug/kotlin")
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

// Framework-only on purpose: the PHP runtime is a ProcessBuilder child, the UI is a
// WebView and the bridge is @JavascriptInterface. No appcompat / material / kiosk
// stack — every dependency would be one more thing the APK carries.
//
// The one dependency (v2.7.1) is the on-device LLM runtime: MediaPipe LLM Inference
// (`tasks-genai`), pure Java on top of one native library. It is what lets a phone run
// a recipe model locally instead of calling Gemini. The model itself is NOT in the APK:
// it is downloaded on consent (LocalAi.kt) into filesDir/models/.
dependencies {
    implementation("com.google.mediapipe:tasks-genai:0.10.35")
}
