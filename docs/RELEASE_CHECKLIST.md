# Release Checklist (Target 1.0.0)

- [x] PHP server lint & SQLite integration tests pass (`tests/server/test_server_integration.php`)
- [x] Protocol state machine, Python SDK, JS SDK, and CLI tests pass
- [x] iOS C `sh_sms_reader` synthetic DB isolation test passes
- [ ] Android APKs built & unit tests pass (running)
- [ ] Physical Android SIM send/receive + 24h/72h endurance test (HARDWARE_PENDING)
- [ ] Physical iPhone 5s iOS 12.5.8 Chimera rootful `.deb` build + SIM send/receive (BLOCKED: Theos/hardware)
- [ ] MySQL 8 & MariaDB 10.6 live DB migration drill (PENDING)
- [ ] Flutter mobile/desktop build (BLOCKED: Flutter SDK not installed)
