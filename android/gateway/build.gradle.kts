plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

android {
    namespace = "io.smsharbor.gateway"
    compileSdk = 35
    defaultConfig {
        applicationId = "io.smsharbor.gateway"
        minSdk = 26
        targetSdk = 35
        versionCode = 900
        versionName = "0.9.0-pre"
    }
    signingConfigs {
        create("release") {
            val ksPath = System.getenv("SMSHARBOR_KEYSTORE_PATH")
            if (!ksPath.isNullOrBlank()) {
                storeFile = file(ksPath)
                storePassword = System.getenv("SMSHARBOR_KEYSTORE_PASS") ?: ""
                keyAlias = System.getenv("SMSHARBOR_KEY_ALIAS") ?: ""
                keyPassword = System.getenv("SMSHARBOR_KEY_PASS") ?: ""
            }
        }
    }
    buildTypes {
        release {
            isMinifyEnabled = false
            val ksPath = System.getenv("SMSHARBOR_KEYSTORE_PATH")
            if (!ksPath.isNullOrBlank()) {
                signingConfig = signingConfigs.getByName("release")
            }
        }
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions {
        jvmTarget = "17"
    }
}

dependencies {
    implementation(project(":common"))
    implementation("androidx.core:core-ktx:1.13.1")
    implementation("androidx.appcompat:appcompat:1.7.0")
    implementation("androidx.work:work-runtime-ktx:2.9.1")
    testImplementation("junit:junit:4.13.2")
}
