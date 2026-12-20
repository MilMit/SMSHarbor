# SMSHarbor Architecture

SMSHarbor is a monorepo with strict boundary separation:
- **`server/`**: PHP 8.2+ monolith (no Node/Redis/Firebase required) for shared hosting and VPS/Docker. Contains `Database`, `Queue` (state machine + fencing), `Http` (REST API + HMAC auth), `Support` (Crypto, PhoneNormalizer, SsrfGuard).
- **`web-dashboard/`**: Lightweight PHP-served HTML/CSS/JS (Persian RTL + English LTR, Light/Dark).
- **`android/`**: Native Kotlin (`common`, `gateway`, `legacy`, `manager`) with `SMSHarborGatewayService` completely decoupled from UI/Flutter.
- **`ios/`**: Native Objective-C/C (`gateway-core`, `sms-engine`, `daemon` `smsharbord` with zero UIKit, `legacy-ui` UIKit for iOS 12, `rootful`/`rootless` Theos packaging).
- **`protocol/`**: Single source of truth (`openapi.yaml`, `state_machine.json`, JSON Schemas, `golden_vectors.json`).
- **`integrations/wordpress/`**: Single GPL-2.0-or-later plugin with WooCommerce HPOS and outbound OTP modules.
- **`sdk/` & `cli/`**: Zero-dependency PHP, Python, JavaScript, and Dart SDKs + `smsharbor` CLI.
