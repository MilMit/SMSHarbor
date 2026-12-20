# Third-Party Notices

SMSHarbor is independently implemented. No AGPLv3 or GPLv3 upstream source code is copied into the Apache-2.0 core modules.

## Build & Runtime Dependencies (Pinned)
- **Android**: AndroidX Core, WorkManager, Room, SQLite, Kotlin Stdlib (Apache-2.0), Google Material Components (Apache-2.0).
- **Server (PHP 8.2+)**: Pure PHP 8.2+ standard library + PDO (PHP License 3.01), zero mandatory third-party runtime packages for shared-hosting compatibility.
- **Web Dashboard**: Vanilla HTML5, CSS3, ES2022 JS (no bundled third-party JS frameworks).
- **Python SDK / Tests**: Python 3.11+ stdlib (`urllib`, `hmac`, `hashlib`, `json`, `sqlite3`) (PSF-2.0); `pytest` (MIT) for test execution only.
- **JavaScript SDK**: Node.js 18+ built-in `fetch` and `node:crypto` (MIT) — zero runtime npm dependencies.
- **WordPress Plugin (`integrations/wordpress`)**: Licensed under GPL-2.0-or-later for WordPress ecosystem compatibility; uses WordPress Core APIs and optional WooCommerce HPOS hooks.
- **iOS Toolchain Reference**: Theos (GPL-3.0-or-later) is an external build system invoked by the developer, not linked into SMSHarbor binaries.
