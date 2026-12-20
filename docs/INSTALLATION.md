# SMSHarbor Installation Guide

## 1. Shared PHP Hosting (Iran / cPanel / DirectAdmin)
1. Upload `dist/SMSHarbor-Gateway-Server.zip` and extract it outside `public_html` (or point the subdomain document root to `smsharbor-server/server/public`).
2. Ensure PHP 8.2+ with `pdo_mysql`, `openssl`, `json` is enabled.
3. Visit `https://your-domain.example/install.php` over HTTPS 443.
4. Complete DB & admin setup. The installer creates `server/config/config.php` and locks itself via `server/storage/.installed.lock`.

## 2. Docker Compose (VPS / Local)
```bash
docker compose up -d
```

## 3. Android Gateway
Install `dist/SMSHarbor-Gateway-Android.apk` (or `SMSHarbor-Gateway-Android-Legacy.apk` for Android 6–7.1). Grant `SEND_SMS`, `READ_PHONE_STATE`, and `POST_NOTIFICATIONS` (API 33+). Follow the Battery Setup Wizard for your OEM.

## 4. iPhone 5s / iOS 12.5.8 (Chimera / Sileo / Rootful)
Build `ios/rootful/Makefile` with Theos on macOS/Linux+Theos (`make package`), copy the `.deb` to the device, and install via `dpkg -i` or Sileo. Verify `launchctl list | grep smsharbor`.
