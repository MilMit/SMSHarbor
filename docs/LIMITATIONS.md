# SMSHarbor Limitations & Honest Boundaries

1. **No Exact-Once SMS Guarantee:** Cellular networks and OS modem APIs cannot provide atomic two-phase commit. Ambiguous outcomes are surfaced as `UNKNOWN` for operator review.
2. **Standard (Non-Jailbroken) iOS:** Cannot send SMS in the background via its own SIM; supported only as `io.smsharbor.manager`.
3. **iPhone 5s / iOS 12.5.8 (Chimera):** Semi-untethered jailbreak is deactivated on full reboot; owner must re-jailbreak before `smsharbord` can resume.
4. **Shared Hosting Cron:** Scheduled messages and webhook retries rely on device polling or host cron; exact-second timing is not guaranteed without a VPS worker.
5. **Carrier Charges:** SMSHarbor does not bypass carrier fees, segment limits, or operator anti-spam policies.
