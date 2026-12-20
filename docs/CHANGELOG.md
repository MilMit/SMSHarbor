# Changelog

## [0.9.0-pre] - 2026-12-20
- Initial unified monorepo implementation:
  - PHP 8.2+ Server (`/api/v1`, MySQL/MariaDB/SQLite, web installer, CLI, RTL/LTR dashboard).
  - Protocol OpenAPI 3.1, formal 13-state machine, JSON schemas, golden vectors.
  - Android native Kotlin modules (`:common`, `:gateway`, `:legacy`, `:manager`).
  - iOS Objective-C/C daemon (`smsharbord`), read-only SQLite SMS reader, rootful/rootless Theos configs.
  - WordPress & WooCommerce HPOS plugin (`integrations/wordpress`).
  - PHP, Python, JavaScript, Dart SDKs and `smsharbor` CLI.
  - Pending: physical hardware SMS send/receive verification, Theos Mach-O `.deb` build, Flutter SDK build.
