# Upstream Research & Licensing Matrix

This document records the upstream projects inspected prior to implementing SMSHarbor, their licenses, technical mechanisms, compatibility evidence, and reuse decisions.

| Repository | License (SPDX) | Maintenance / Notes | Useful Mechanisms | OS Targets | Reuse Decision |
|---|---|---|---|---|---|
| `capcom6/android-sms-gateway` | `Apache-2.0` | Active Android SMS gateway ecosystem | Foreground service, local vs remote mode, webhook signing, multi-part SMS | Android 5.0+ (varies by release) | **Reference architecture only** — independent Kotlin implementation in `android/` |
| `android-sms-gateway/server` | `Apache-2.0` | Companion Go/server implementation | Device polling, message queue, webhook delivery | Linux/Docker | **Reference only** — SMSHarbor uses PHP 8.2+ monolith for Iran shared-hosting compatibility |
| `textbee/textbee` | `AGPL-3.0` | Active | Android gateway + REST API | Android | **Do NOT copy code** (AGPL-3.0 incompatible with Apache-2.0 core) |
| `NdoleStudio/httpsms` | `AGPL-3.0` | Active | Heartbeat, SIM selection, webhooks | Android | **Do NOT copy code** (AGPL-3.0) |
| `traccar/traccar-sms-gateway` | `GPL-3.0` | Maintained | Minimalist Android HTTP-to-SMS relay | Android | **Do NOT copy code** (GPL-3.0) |
| `FossifyOrg/Messages` | `GPL-3.0` | Active | Android SMS/MMS thread & subscription handling | Android | **Do NOT copy code** (GPL-3.0) |
| `itsjunetime/smserver` (formerly `jsupa/smserver`) | `GPL-3.0` | Historical/archived-leaning | `libsmserver` tweak bridge into Messages/IMCore | iOS 13+ (SwiftUI) | **Do NOT copy code** (GPL-3.0, SwiftUI requires iOS 13+, incompatible with iOS 12 UI) |
| `sgtaziz/WebMessage-Tweak` / `WebMessage` | `GPL-3.0` / Check repo | Historical | iOS 12+ tweak IPC for SMS/iMessage | iOS 12–14 | **Reference only** — SMSHarbor implements clean Objective-C/C daemon + narrow bridge |
| `strayfade/imessage` | `AGPL-3.0` | Reference | iMessage/SMS daemon bridge concepts | macOS/iOS | **Do NOT copy code** (AGPL-3.0) |
| `theos/theos` | `GPL-3.0-or-later` | Active | Rootful & rootless `.deb` packaging, `THEOS_PACKAGE_SCHEME=rootless` | iOS 12–17+ | **External build tool only** (not linked into binaries) |
| `ushahidi/SMSSync` | `LGPL-3.0` | Legacy/unmaintained | Historical Android-to-PHP sync patterns | Legacy Android | **Historical reference only** |
| `playsms/playsms` | `GPL-3.0` | Maintained | PHP gateway abstraction | Linux/PHP | **Do NOT copy code** (GPL-3.0) |
| `KDE/kdeconnect-android` | `GPL-2.0-or-later` | Active | Optional notification/SMS bridge concepts | Android/Desktop | **Optional integration contract only** |

## Licensing Conclusion
- **SMSHarbor Core** (`server/`, `android/`, `ios/`, `mobile-manager/`, `desktop-manager/`, `sdk/`, `cli/`, `web-dashboard/`, `protocol/`): **Apache-2.0** (independently written).
- **SMSHarbor for WordPress** (`integrations/wordpress/`): **GPL-2.0-or-later** (compatible with WordPress and WooCommerce).
- **Official References Consulted**: Android `SmsManager`, `SubscriptionManager`, Foreground Service types (`remoteMessaging` restrictions), Doze/Standby; Theos Rootless & Packaging docs; WordPress HTTP API (`wp_safe_remote_*`), HPOS, nonces, capabilities.
