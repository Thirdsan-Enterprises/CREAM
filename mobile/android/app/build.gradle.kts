import java.util.Properties

plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

val keystoreProperties = Properties()
val keystorePropertiesFile = rootProject.file("key.properties")
if (keystorePropertiesFile.exists()) {
    keystoreProperties.load(keystorePropertiesFile.inputStream())
}

android {
    namespace = "ug.co.cream.cream_pos"
    compileSdk = flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        // TODO: Specify your own unique Application ID (https://developer.android.com/studio/build/application-id.html).
        applicationId = "ug.co.cream.cream_pos"
        // You can update the following values to match your application needs.
        // For more information, see: https://flutter.dev/to/review-gradle-config.
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    // One app per client (BRAND): its own id, name and icon, so a phone can
    // have both. Build with: flutter build apk --flavor moonrays
    //   --dart-define=BRAND=moonrays   (Cream: --flavor cream, as before).
    // The app name per brand comes from resValue (off by default in AGP 9).
    buildFeatures {
        resValues = true
    }
    flavorDimensions += "brand"
    productFlavors {
        create("cream") {
            dimension = "brand"
            applicationId = "ug.co.cream.cream_pos"
            resValue("string", "app_name", "Cream POS")
        }
        create("moonrays") {
            dimension = "brand"
            applicationId = "ug.co.moonrays.pos"
            resValue("string", "app_name", "Moon Rays POS")
        }
    }

    signingConfigs {
        if (keystorePropertiesFile.exists()) {
            create("release") {
                // keystoreProperties["storeFile"] is relative to android/ (where key.properties
                // lives), not this module's directory (android/app/) — resolve against rootProject.
                storeFile = rootProject.file(keystoreProperties["storeFile"] as String)
                storePassword = keystoreProperties["storePassword"] as String
                keyAlias = keystoreProperties["keyAlias"] as String
                keyPassword = keystoreProperties["keyPassword"] as String
            }
        }
    }

    buildTypes {
        release {
            // Signed with the Cream POS release keystore when key.properties is present
            // (CI decodes it from a secret); falls back to the debug key locally so
            // `flutter run --release` still works without it.
            signingConfig = if (keystorePropertiesFile.exists()) {
                signingConfigs.getByName("release")
            } else {
                signingConfigs.getByName("debug")
            }
        }
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

flutter {
    source = "../.."
}
