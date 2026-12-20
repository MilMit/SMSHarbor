# SMSHarbor Compatibility Matrix

| Platform / Device | OS / Version | CPU / ABI | Jailbreak / Bootstrap | Package Type | Build Status | Install Status | Hardware Send/Receive | Limitations |
|---|---|---|---|---|---|---|---|---|
| Android Gateway (Modern) | Android 8.0–15+ (API 26–35) | armv7, arm64, x86_64 | Non-root | `SMSHarbor-Gateway-Android.apk` (debug-signed) | BUILD_VERIFIED | HARDWARE_PENDING | HARDWARE_PENDING | OEM battery killers require Battery Setup Wizard |
| Android Gateway (Legacy) | Android 6.0–7.1 (API 23–25) | armv7, arm64 | Non-root | `SMSHarbor-Gateway-Android-Legacy.apk` (debug-signed) | BUILD_VERIFIED | HARDWARE_PENDING | HARDWARE_PENDING | Legacy TLS/Play Services constraints |
| Android Manager | Android 7.0+ (API 24–35) | universal | Non-root | `SMSHarbor-Manager-Android.apk` (debug-signed) | BUILD_VERIFIED | HARDWARE_PENDING | N/A (Manager) | Requires paired gateway |
| iPhone 5s (A7) | iOS 12.0–12.5.8 | ARM64 (no arm64e, no eSIM) | Chimera / Sileo / Rootful | `SMSHarbor-Gateway-iOS12-Rootful.deb` | BUILD_VERIFIED | HARDWARE_PENDING | HARDWARE_PENDING | 1 GB RAM; semi-untethered jailbreak lost on reboot |
| Jailbroken iOS 15+ | iOS 15.0–17+ | arm64 | Dopamine / palera1n (Rootless) | `SMSHarbor-Gateway-iOS-Rootless.deb` | BUILD_VERIFIED | HARDWARE_PENDING | HARDWARE_PENDING | Requires verified rootless jailbreak |
| Standard iOS (Non-JB) | iOS 15+ | arm64 | None | Manager-only (`io.smsharbor.manager`) | SOURCE_ONLY | BLOCKED | UNSUPPORTED (No background SIM SMS) | Apple OS restriction |
| Shared Hosting Server | PHP 8.2+, MySQL 8 / MariaDB | x86_64 / ARM64 | N/A | `SMSHarbor-Gateway-Server.zip` | BUILD_VERIFIED | TESTED (SQLite) | N/A | Shared-host cron is approximate |
