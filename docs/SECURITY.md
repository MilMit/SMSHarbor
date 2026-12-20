# Security Policy

- **Supported Versions:** `0.9.0-pre` (pre-release) and `1.0.0` (once released).
- **Reporting Vulnerabilities:** Do NOT open public GitHub issues for security bugs. Contact the maintainer (MilMit) privately.
- **Hardening Checklist:**
  - Always terminate TLS 1.2+ on HTTPS 443.
  - Never expose `server/config/config.php` or `server/storage/` inside the web document root.
  - Rotate device HMAC secrets and API keys immediately if a device is lost (`POST /api/v1/devices/{id}/revoke`).
