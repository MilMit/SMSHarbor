# SMSHarbor — Universal Self-Hosted SMS Gateway

**Your SIM. Your Messages. Your Control.**

> **Version:** `0.9.0-pre` (Target: `1.0.0` — awaiting physical Android & iPhone 5s iOS 12.5.8 hardware verification)  
> **Languages:** English (LTR) & Persian / فارسی (RTL) ([README.fa.md](README.fa.md))

SMSHarbor is an open-source, self-hosted SMS gateway for **non-root Android** and **jailbroken iOS** (starting with iPhone 5s / A7 / ARM64 / iOS 12.5.8 / Chimera / Sileo / rootful), with a **PHP 8.2+ server** designed for shared hosting (HTTPS 443) or VPS/Docker, a **REST API (`/api/v1`)**, **HMAC-signed webhooks**, **WordPress & WooCommerce (HPOS)** plugin, **SDKs** (PHP, Python, JS, Dart), and **CLI**.

## Key Architecture & Honest Boundaries
- **No fake exact-once SMS:** HTTP `202` on `POST /api/v1/messages` means `QUEUED` only. Ambiguous leases after device ACK transition to `UNKNOWN` (never auto-retried).
- **Standard non-jailbroken iOS:** Supported as **Manager-only** (`io.smsharbor.manager`), never claims automatic background SIM sending.
- **Privacy by default:** Personal SMS/OTP forwarding is disabled by default; business inbound requires explicit owner allowlist.
- **Iran shared hosting ready:** Zero mandatory Node, Redis, or Firebase in production.

## Quickstart
1. **Server:** Upload `dist/SMSHarbor-Gateway-Server.zip` to your PHP 8.2+ host, point document root to `server/public`, and open `/install.php`.
2. **WordPress / WooCommerce:** Install `dist/SMSHarbor-Gateway-WordPress.zip`.
3. **Android Gateway:** Install `SMSHarbor-Gateway-Android.apk` (`io.smsharbor.gateway`), pair via QR/token, and follow the built-in OEM Battery Setup Wizard.
4. **iOS 12 (iPhone 5s Chimera Rootful):** Build `ios/rootful/` with Theos (`make package`) on macOS/Linux+Theos (blocked on this build host due to missing Theos/iOS SDK).

## Documentation
- [Architecture](docs/ARCHITECTURE.md) | [Protocol](docs/PROTOCOL.md) | [Threat Model](docs/THREAT_MODEL.md)
- [Compatibility Matrix](docs/COMPATIBILITY.md) | [Feature Matrix](docs/FEATURE_MATRIX.json)
- [Test Report](docs/TEST_REPORT.md) | [Limitations](docs/LIMITATIONS.md) | [Upstream Research](docs/research/UPSTREAM_MATRIX.md)
- [Brand](docs/BRAND.md) | [SEO](docs/SEO.md)
