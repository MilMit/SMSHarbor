<div align="center">
  <img src="docs/brand/smsharbor-logo.svg" alt="SMSHarbor Logo" width="110" height="110" />
  <h1>SMSHarbor</h1>
  <p><strong>Your SIM. Your Messages. Your Control.</strong></p>
  <p>Universal Self-Hosted SMS Gateway for <strong>Android</strong>, <strong>Jailbroken iOS</strong>, <strong>PHP 8.2+ Shared Hosting</strong>, and <strong>WordPress / WooCommerce</strong></p>

  <p>
    <a href="https://github.com/MilMit/SMSHarbor/releases/tag/v0.9.0-pre"><img src="https://img.shields.io/badge/release-v0.9.0--pre-1677D2?style=for-the-badge" alt="Release v0.9.0-pre"></a>
    <img src="https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.2+">
    <img src="https://img.shields.io/badge/Android-Gateway%20%7C%20Legacy-3DDC84?style=for-the-badge&logo=android&logoColor=black" alt="Android">
    <img src="https://img.shields.io/badge/iOS-12.5.8%20Chimera%20%7C%20Rootless-0FAEB8?style=for-the-badge&logo=apple&logoColor=white" alt="iOS">
    <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-10B981?style=for-the-badge" alt="License"></a>
  </p>

  <p>
    <a href="README.fa.md">🇮🇷 نسخه فارسی (Persian)</a> •
    <a href="https://github.com/MilMit/SMSHarbor/releases/latest">📦 Download Releases</a> •
    <a href="docs/ARCHITECTURE.md">📐 Architecture</a> •
    <a href="docs/API.md">🔌 REST API</a> •
    <a href="docs/WORDPRESS.md">🛒 WordPress & WooCommerce</a>
  </p>
</div>

---

## Dashboard Preview

<div align="center">
  <img src="docs/screenshots/dashboard/desktop-1440-fa-light.png" alt="SMSHarbor Persian RTL Dashboard" width="49%" />
  <img src="docs/screenshots/dashboard/desktop-1440-en-ltr.png" alt="SMSHarbor English LTR Dashboard" width="49%" />
</div>

---

## Why SMSHarbor?

- **Zero Mandatory Heavy Stack:** Runs on standard **PHP 8.2+ Shared Hosting** (MySQL 8 / MariaDB / SQLite) over **HTTPS 443** — no mandatory Node.js, Redis, or Firebase in production.
- **Multi-Platform Gateways:**
  - **Android (Non-Root):** Foreground service, multi-SIM selection (`SubscriptionManager`), USSD & carrier-SMS balance parsing, detailed `SmsManager` error/delivery reporting, OEM Battery Setup Wizard, and Local LAN mDNS mode.
  - **Jailbroken iOS (`iOS 12.5.8 Chimera Rootful` & `iOS 15+ Rootless`):** Lightweight `smsharbord` LaunchDaemon (zero UIKit in daemon), read-only `sms.db` inbound/status observer, `CoreTelephony` carrier & `IOKit` battery telemetry, `/etc/rc.d/` auto-start on re-jailbreak, and a compact UIKit control app with live log console.
  - **Standard Non-Jailbroken iOS:** Supported strictly as **Manager-only** (never claims background SIM sending).
- **Smart Routing & Cost Control:** Rule-based routing (`high`/OTP, `normal`, `low`, `wordpress`, `csv_batch` -> target device/SIM), daily SIM quotas, automatic low-balance deprioritization & `sim.low_balance` alerts, Quiet Hours deferral, and per-SIM cost accounting.
- **Modern Zero-Build Web Dashboard:** Bilingual **Persian RTL (`Vazirmatn`)** & **English LTR**, live 5s polling, pure-JS SVG charts & SVG QR pairing/2FA codes, two-way Conversations & Quick Reply, Templates & Contacts CRUD, CSV Batcher, CSV Export (UTF-8 BOM), brute-force rate limiting, and TOTP 2FA enforcement.

---

## Honest Engineering Invariants

1. **No Fake Exact-Once SMS:** `POST /api/v1/messages` returns `HTTP 202` (`QUEUED`), never pretending a message is delivered before the carrier confirms.
2. **Safe Lease Fencing (`UNKNOWN` Never Auto-Retried):** If a lease expires after device `ACK`, the message transitions to `UNKNOWN` for manual operator inspection — preventing duplicate SMS charges.
3. **Privacy First:** Personal SMS/OTP forwarding to external websites is disabled by default; business inbound ingestion requires explicit device `business` scope.
4. **SSRF & Webhook Security:** Strict HTTPS validation, private-IP blocking, HMAC-SHA256 signatures with timestamp anti-replay, and automatic retention cleanup.

---

## Quickstart

| Component | Artifact | Setup |
| :--- | :--- | :--- |
| **Server & Web Dashboard** | [`SMSHarbor-Gateway-Server.zip`](https://github.com/MilMit/SMSHarbor/releases/latest) | Upload to PHP 8.2+ host, point webroot to `server/public`, open `/install.php`. |
| **Android Gateway** | [`SMSHarbor-Gateway-Android.apk`](https://github.com/MilMit/SMSHarbor/releases/latest) | Install APK, scan 10m QR from dashboard, grant SMS/Phone permissions & disable battery optimization. |
| **iOS 12 Rootful (iPhone 5s)** | [`SMSHarbor-Gateway-iOS12-Rootful.deb`](https://github.com/MilMit/SMSHarbor/releases/latest) | Install `.deb` via Sileo/Filza/`dpkg -i`, scan QR in **SMSHarbor** app. |
| **iOS 15+ Rootless** | [`SMSHarbor-Gateway-iOS-Rootless.deb`](https://github.com/MilMit/SMSHarbor/releases/latest) | Install `.deb` on Dopamine / palera1n rootless jailbreak. |
| **WordPress & WooCommerce** | [`SMSHarbor-Gateway-WordPress.zip`](https://github.com/MilMit/SMSHarbor/releases/latest) | Upload in WordPress Plugins, set API URL + Scoped API Key, configure order templates. |
| **SDKs & CLI** | [`SMSHarbor-Gateway-SDKs.zip`](https://github.com/MilMit/SMSHarbor/releases/latest) | PHP, Python, JavaScript/TypeScript, Kotlin, Dart + `cli/smsharbor`. |

---

## Documentation

- [Architecture](docs/ARCHITECTURE.md) · [Protocol & State Machine](docs/PROTOCOL.md) · [Threat Model](docs/THREAT_MODEL.md)
- [Shared Hosting Guide](docs/SHARED_HOSTING.md) · [Chimera iOS 12 Guide](docs/CHIMERA.md) · [Android Guide](docs/ANDROID.md)
- [WordPress](docs/WORDPRESS.md) · [WooCommerce](docs/WOOCOMMERCE.md) · [Troubleshooting](docs/TROUBLESHOOTING.md)
- [Compatibility Matrix](docs/COMPATIBILITY.md) · [Test Report](docs/TEST_REPORT.md) · [Limitations](docs/LIMITATIONS.md)
