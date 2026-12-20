# Privacy & Data Handling

- **Personal vs Business Isolation:** Personal conversations are never exposed to website/WooCommerce API keys.
- **Inbound SMS:** Inbound personal/OTP forwarding is disabled by default. Business inbound requires explicit owner allowlist.
- **Log Redaction:** Raw SMS bodies, phone numbers (where possible), API keys, and pairing tokens are excluded from diagnostic exports and audit logs.
