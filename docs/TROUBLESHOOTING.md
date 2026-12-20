# SMSHarbor Troubleshooting Guide

1. **HTTP 401 on Device Endpoints:** Check device clock sync (UTC ±300s skew), verify `X-SMSHarbor-Nonce` is unique per request, and ensure the device was not revoked.
2. **HTTP 409 on `POST /api/v1/messages`:** `Idempotency-Key` was reused with a different payload. Generate a new key for a new message.
3. **Message Stuck in `UNKNOWN`:** The device ACKed the job, then the lease expired before a `SENT`/`FAILED` callback arrived. Inspect device history and resolve manually via the dashboard (`Mark SENT` or `Mark FAILED`); SMSHarbor never auto-retries `UNKNOWN`.
4. **Android Background Service Stopped:** Open the in-app **Battery Setup Wizard** and set Battery to Unrestricted / Autostart for your OEM (Samsung, Xiaomi, Huawei, Oppo, Vivo, OnePlus).
5. **iPhone 5s / iOS 12.5.8 After Reboot:** Chimera is semi-untethered; re-open Chimera to re-jailbreak, then verify `launchctl list | grep smsharbor`.
