plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

android {
    namespace = "io.smsharbor.manager"
    compileSdk = 35
    defaultConfig {
        applicationId = "io.smsharbor.manager"
        minSdk = 24
        targetSdk = 35
        versionCode = 900
        versionName = "0.9.0-pre"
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
}
