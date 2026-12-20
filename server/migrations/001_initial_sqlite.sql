-- SMSHarbor Initial Schema (SQLite 3.35+ single-user / test / local mode)
PRAGMA foreign_keys = ON;
PRAGMA journal_mode = WAL;

CREATE TABLE IF NOT EXISTS schema_versions (
    version TEXT PRIMARY KEY,
    applied_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS tenants (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    slug TEXT NOT NULL UNIQUE,
    profile_mode TEXT NOT NULL DEFAULT 'business',
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS users (
    id TEXT PRIMARY KEY,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    totp_secret_enc TEXT NULL,
    totp_enabled INTEGER NOT NULL DEFAULT 0,
    recovery_codes_hash TEXT NULL,
    locale TEXT NOT NULL DEFAULT 'en',
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS roles (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    UNIQUE(tenant_id, name)
);

CREATE TABLE IF NOT EXISTS permissions (
    id TEXT PRIMARY KEY,
    code TEXT NOT NULL UNIQUE,
    description TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS membership (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    role_id TEXT NOT NULL REFERENCES roles(id),
    created_at TEXT NOT NULL,
    UNIQUE(tenant_id, user_id)
);

CREATE TABLE IF NOT EXISTS sessions (
    id TEXT PRIMARY KEY,
    user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    tenant_id TEXT NOT NULL,
    csrf_token TEXT NOT NULL,
    ip_hash TEXT NOT NULL,
    user_agent TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS device_groups (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    profile_scope TEXT NOT NULL DEFAULT 'business',
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS devices (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    group_id TEXT NULL REFERENCES device_groups(id) ON DELETE SET NULL,
    name TEXT NOT NULL,
    platform TEXT NOT NULL,
    os_version TEXT NOT NULL,
    app_version TEXT NOT NULL,
    profile_scope TEXT NOT NULL DEFAULT 'business',
    status TEXT NOT NULL DEFAULT 'offline',
    priority INTEGER NOT NULL DEFAULT 100,
    daily_quota INTEGER NOT NULL DEFAULT 500,
    last_seen_at TEXT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS pairing_tokens (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    token_hash TEXT NOT NULL UNIQUE,
    scopes_json TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    used_at TEXT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS device_sessions (
    id TEXT PRIMARY KEY,
    device_id TEXT NOT NULL REFERENCES devices(id) ON DELETE CASCADE,
    tenant_id TEXT NOT NULL,
    hmac_secret_enc TEXT NOT NULL,
    key_version INTEGER NOT NULL DEFAULT 1,
    revoked_at TEXT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS device_capabilities (
    device_id TEXT PRIMARY KEY REFERENCES devices(id) ON DELETE CASCADE,
    can_send_sms INTEGER NOT NULL DEFAULT 0,
    can_receive_sms INTEGER NOT NULL DEFAULT 0,
    can_select_sim INTEGER NOT NULL DEFAULT 0,
    can_delivery_report INTEGER NOT NULL DEFAULT 0,
    supports_local_mode INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS device_health (
    device_id TEXT PRIMARY KEY REFERENCES devices(id) ON DELETE CASCADE,
    health_state TEXT NOT NULL DEFAULT 'OFFLINE',
    battery_pct INTEGER NULL,
    is_charging INTEGER NULL,
    network_type TEXT NULL,
    service_running INTEGER NOT NULL DEFAULT 0,
    evidence_json TEXT NULL,
    reported_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS sim_cards (
    id TEXT PRIMARY KEY,
    device_id TEXT NOT NULL REFERENCES devices(id) ON DELETE CASCADE,
    tenant_id TEXT NOT NULL,
    app_sim_key TEXT NOT NULL,
    slot_index INTEGER NOT NULL DEFAULT 0,
    display_label TEXT NOT NULL,
    carrier_name TEXT NULL,
    is_esim INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    daily_quota INTEGER NOT NULL DEFAULT 300,
    updated_at TEXT NOT NULL,
    UNIQUE(device_id, app_sim_key)
);

CREATE TABLE IF NOT EXISTS contacts (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    phone_e164 TEXT NOT NULL,
    display_name TEXT NULL,
    created_at TEXT NOT NULL,
    UNIQUE(tenant_id, phone_e164)
);

CREATE TABLE IF NOT EXISTS conversations (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    device_id TEXT NOT NULL,
    profile_scope TEXT NOT NULL DEFAULT 'business',
    peer_e164 TEXT NOT NULL,
    last_message_at TEXT NOT NULL,
    unread_count INTEGER NOT NULL DEFAULT 0,
    is_archived INTEGER NOT NULL DEFAULT 0,
    UNIQUE(tenant_id, device_id, peer_e164)
);

CREATE TABLE IF NOT EXISTS messages (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    direction TEXT NOT NULL,
    profile_scope TEXT NOT NULL DEFAULT 'business',
    recipient_e164 TEXT NOT NULL,
    sender_e164 TEXT NULL,
    body_enc TEXT NOT NULL,
    body_sha256 TEXT NOT NULL,
    encoding TEXT NOT NULL DEFAULT 'GSM-7',
    segment_count INTEGER NOT NULL DEFAULT 1,
    transport TEXT NOT NULL DEFAULT 'sms',
    state TEXT NOT NULL,
    device_id TEXT NULL,
    sim_id TEXT NULL,
    client_reference TEXT NULL,
    priority TEXT NOT NULL DEFAULT 'normal',
    expires_at TEXT NOT NULL,
    scheduled_at TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS message_parts (
    id TEXT PRIMARY KEY,
    message_id TEXT NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
    part_index INTEGER NOT NULL,
    state TEXT NOT NULL,
    carrier_code TEXT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE(message_id, part_index)
);

CREATE TABLE IF NOT EXISTS message_queue (
    id TEXT PRIMARY KEY,
    message_id TEXT NOT NULL UNIQUE REFERENCES messages(id) ON DELETE CASCADE,
    tenant_id TEXT NOT NULL,
    target_device_id TEXT NULL,
    target_sim_id TEXT NULL,
    priority_weight INTEGER NOT NULL DEFAULT 50,
    available_at TEXT NOT NULL,
    leased_by_device_id TEXT NULL,
    lease_token TEXT NULL,
    lease_generation INTEGER NOT NULL DEFAULT 0,
    lease_expires_at TEXT NULL,
    acked_at TEXT NULL,
    attempt_count INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS message_attempts (
    id TEXT PRIMARY KEY,
    message_id TEXT NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
    device_id TEXT NOT NULL,
    lease_generation INTEGER NOT NULL,
    state TEXT NOT NULL,
    error_code TEXT NULL,
    error_detail TEXT NULL,
    started_at TEXT NOT NULL,
    finished_at TEXT NULL
);

CREATE TABLE IF NOT EXISTS message_events (
    id TEXT PRIMARY KEY,
    message_id TEXT NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
    tenant_id TEXT NOT NULL,
    actor TEXT NOT NULL,
    from_state TEXT NULL,
    to_state TEXT NOT NULL,
    attempt_generation INTEGER NULL,
    metadata_json TEXT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS delivery_reports (
    id TEXT PRIMARY KEY,
    message_id TEXT NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
    part_index INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL,
    raw_code TEXT NULL,
    reported_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS scheduled_messages (
    message_id TEXT PRIMARY KEY REFERENCES messages(id) ON DELETE CASCADE,
    run_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS templates (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    body TEXT NOT NULL,
    variables_json TEXT NOT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS api_clients (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    scopes_json TEXT NOT NULL,
    allow_inbound_business INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS api_keys (
    id TEXT PRIMARY KEY,
    client_id TEXT NOT NULL REFERENCES api_clients(id) ON DELETE CASCADE,
    tenant_id TEXT NOT NULL,
    key_prefix TEXT NOT NULL,
    key_hash TEXT NOT NULL UNIQUE,
    revoked_at TEXT NULL,
    last_used_at TEXT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS webhooks (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    url TEXT NOT NULL,
    events_json TEXT NOT NULL,
    secret_enc TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    failure_count INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS webhook_deliveries (
    id TEXT PRIMARY KEY,
    webhook_id TEXT NOT NULL REFERENCES webhooks(id) ON DELETE CASCADE,
    event_id TEXT NOT NULL,
    event_type TEXT NOT NULL,
    http_status INTEGER NULL,
    response_redacted TEXT NULL,
    attempt_count INTEGER NOT NULL DEFAULT 0,
    next_retry_at TEXT NULL,
    delivered_at TEXT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS routing_rules (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    profile_scope TEXT NOT NULL DEFAULT 'business',
    target_group_id TEXT NULL,
    priority INTEGER NOT NULL DEFAULT 100,
    is_active INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS rate_limits (
    bucket_key TEXT PRIMARY KEY,
    window_start TEXT NOT NULL,
    hit_count INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS consent_records (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL,
    recipient_e164 TEXT NOT NULL,
    purpose TEXT NOT NULL,
    consented_at TEXT NOT NULL,
    revoked_at TEXT NULL
);

CREATE TABLE IF NOT EXISTS suppression_lists (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL,
    recipient_e164 TEXT NOT NULL,
    reason TEXT NOT NULL DEFAULT 'STOP',
    created_at TEXT NOT NULL,
    UNIQUE(tenant_id, recipient_e164)
);

CREATE TABLE IF NOT EXISTS notifications (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL,
    severity TEXT NOT NULL DEFAULT 'info',
    title TEXT NOT NULL,
    body_redacted TEXT NOT NULL,
    is_read INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS audit_logs (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL,
    actor_type TEXT NOT NULL,
    actor_id TEXT NOT NULL,
    action TEXT NOT NULL,
    resource_type TEXT NOT NULL,
    resource_id TEXT NOT NULL,
    metadata_json TEXT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS system_settings (
    setting_key TEXT PRIMARY KEY,
    setting_value TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS idempotency_records (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    payload_sha256 TEXT NOT NULL,
    response_status INTEGER NOT NULL,
    response_body TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    UNIQUE(tenant_id, idempotency_key)
);

CREATE TABLE IF NOT EXISTS nonce_records (
    nonce_hash TEXT PRIMARY KEY,
    device_id TEXT NOT NULL,
    expires_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS key_versions (
    version INTEGER PRIMARY KEY,
    algorithm TEXT NOT NULL DEFAULT 'AES-256-GCM',
    created_at TEXT NOT NULL,
    retired_at TEXT NULL
);

CREATE TABLE IF NOT EXISTS transactional_outbox (
    id TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL,
    event_type TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    dispatched_at TEXT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS retention_jobs (
    id TEXT PRIMARY KEY,
    data_type TEXT NOT NULL,
    retention_days INTEGER NOT NULL,
    last_run_at TEXT NULL,
    deleted_count INTEGER NOT NULL DEFAULT 0
);
