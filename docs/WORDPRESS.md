# SMSHarbor for WordPress — Setup Guide

1. Install `dist/SMSHarbor-Gateway-WordPress.zip` via **Plugins -> Add New -> Upload Plugin** (or extract into `wp-content/plugins/smsharbor/`).
2. Activate **SMSHarbor for WordPress & WooCommerce**.
3. Go to **Settings -> SMSHarbor** and configure:
   - **API Base URL (HTTPS):** Your self-hosted SMSHarbor server URL.
   - **Scoped API Key:** Create a scoped business API key (do NOT grant personal inbox access).
   - **Default Device ID / SIM ID:** Optional explicit gateway/SIM ID.
4. Note: `POST /api/v1/messages` returns HTTP `202` (`QUEUED`), never `DELIVERED`. Outbound OTP (`SMSHarbor_WP_OTP`) hashes tokens with `wp_salt('auth')` and never reads incoming SMS.
