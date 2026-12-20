# SMSHarbor Test Report (Build Host Verification)

**Version:** `0.9.0-pre`  
**Host:** Linux x86_64 (PHP 8.5.4 + LAMPP PHP 7.4.33 w/ pdo_sqlite, Python 3.11.0, Node v22.22.1, GCC 15.2.0, OpenJDK 17, Android SDK 35/36)

## Executed Automated Tests
| Suite | Command | Result | Scope |
|---|---|---|---|
| PHP Lint (Server, Dashboard, WP) | `find server web-dashboard integrations/wordpress -name '*.php' -exec php -l {} +` | **PASS** (23 files, 0 errors) | Syntax & strict types |
| PHP Server Integration | `/opt/lampp/bin/php -d assert.exception=1 tests/server/test_server_integration.php` | **PASS** | SQLite migrations, idempotency 202/409, lease fencing, state machine, SSRF guard, HMAC replay |
| Protocol & Python SDK / CLI | `pytest -q tests/protocol/test_protocol_and_sdks.py` | **PASS** (3 passed) | State machine invariants, Python HMAC webhook verify, `cli/smsharbor doctor` |
| JavaScript SDK | `node --test tests/sdk/test_js_sdk.mjs` | **PASS** (1 passed) | Node `verifyWebhook` valid/tampered/stale |
| iOS C Core (`sh_sms_reader`) | `gcc -Wall -Wextra -Werror ... -lsqlite3 && /tmp/test_sms_reader` | **PASS** | Read-only SQLite SMS isolation from iMessage |
| Android Gradle Build & Unit Tests | `gradle :common:testDebugUnitTest :gateway:assembleDebug :legacy:assembleDebug :manager:assembleDebug` | **PASS** (123 tasks, 0 errors) | Kotlin unit tests + 3 debug APKs built |
| iOS Mach-O `.deb` Build (`smsharbord`) | `xcrun --sdk iphoneos clang -arch arm64 -miphoneos-version-min=12.0/15.0` + `dpkg-deb` | **PASS** (`BUILD_VERIFIED`) | `SMSHarbor-Gateway-iOS12-Rootful.deb` & `SMSHarbor-Gateway-iOS-Rootless.deb` (`otool -L` confirmed zero UIKit) |
| Flutter Mobile/Desktop Build | `flutter build` | **BLOCKED** | Flutter SDK not installed on host |
| Physical Hardware SMS Send/Receive | Android & iPhone 5s iOS 12.5.8 | **HARDWARE_PENDING** | Requires physical devices & test SIMs |
