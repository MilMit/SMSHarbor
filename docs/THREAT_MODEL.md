# SMSHarbor Threat Model

## Trust Boundaries
1. **API Clients -> Server (`/api/v1`)**: Authenticated via Bearer API key (SHA-256 hashed in `api_keys`), tenant-scoped, rate-limited, idempotency-protected.
2. **Gateway Devices -> Server**: Authenticated via HMAC-SHA256 over canonical `METHOD\nPATH\nTIMESTAMP\nNONCE\nBODY_SHA256` with ±300s skew and `nonce_records` replay cache.
3. **Server -> Webhooks**: Outbound HTTPS only (`SsrfGuard` blocks loopback, RFC1918, link-local, `169.254.169.254` metadata, and non-HTTPS by default).
4. **At-Rest Encryption**: Message bodies and device HMAC secrets are encrypted with AES-256-GCM (`Crypto::encrypt`). **At-rest encryption is NOT end-to-end encryption (E2EE)**: the server holds the encryption key to dispatch jobs to devices.

## Mitigated Threats
- **Duplicate SMS on retry/timeout**: Idempotency key bound to canonical payload SHA-256 (`409` on mismatch); lease fencing tokens (`lease_generation`) prevent stale devices from ACKing; expired acked leases become `UNKNOWN` and are never auto-retried.
- **Cross-tenant reads**: Every SQL query filters by authenticated `tenant_id`.
- **OTP / Personal SMS leakage**: Inbound personal SMS forwarding is off by default; WordPress plugin never reads incoming OTPs.
