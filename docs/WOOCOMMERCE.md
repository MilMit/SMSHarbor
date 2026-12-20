# SMSHarbor for WooCommerce (HPOS Compatible)

- Declares `custom_order_tables` (HPOS) compatibility via `FeaturesUtil::declare_compatibility`.
- Hooks `woocommerce_order_status_changed` with per-order/per-status debouncing (`_smsharbor_sent_<status>`).
- Uses deterministic `Idempotency-Key` (`wc_<order_id>_<status>`) and `wp_safe_remote_post` with an 8-second timeout so checkout is never blocked indefinitely.
- Allowed template variables: `{customer_name}`, `{order_id}`, `{order_total}`, `{order_status}`, `{site_name}`, `{site_url}`, `{tracking_number}`, `{payment_status}`.
