-- SMSHarbor Initial Schema (MySQL 8.0+ / MariaDB 10.6+)
-- All timestamps are UTC DATETIME(3) or TIMESTAMP.

CREATE TABLE IF NOT EXISTS schema_versions (
    version VARCHAR(32) PRIMARY KEY,
    applied_at DATETIME(3) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenants (
    id CHAR(36) PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    slug VARCHAR(64) NOT NULL UNIQUE,
    profile_mode ENUM('personal', 'business', 'combined') NOT NULL DEFAULT 'business',
    created_at DATETIME(3) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id CHAR(36) PRIMARY KEY,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    totp_secret_enc TEXT NULL,
    totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
    recovery_codes_hash TEXT NULL,
    locale VARCHAR(16) NOT NULL DEFAULT 'en',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(3) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS roles (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    name VARCHAR(64) NOT NULL,
    UNIQUE KEY uq_roles_tenant_name (tenant_id, name),
    CONSTRAINT fk_roles_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS permissions (
    id CHAR(36) PRIMARY KEY,
    code VARCHAR(96) NOT NULL UNIQUE,
    description VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS membership (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    user_id CHAR(36) NOT NULL,
    role_id CHAR(36) NOT NULL,
    created_at DATETIME(3) NOT NULL,
    UNIQUE KEY uq_membership (tenant_id, user_id),
    CONSTRAINT fk_mem_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_mem_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_mem_role FOREIGN KEY (role_id) REFERENCES roles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sessions (
    id CHAR(64) PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    tenant_id CHAR(36) NOT NULL,
    csrf_token CHAR(64) NOT NULL,
    ip_hash CHAR(64) NOT NULL,
    user_agent VARCHAR(255) NOT NULL,
    expires_at DATETIME(3) NOT NULL,
    created_at DATETIME(3) NOT NULL,
    INDEX idx_sessions_expires (expires_at),
    CONSTRAINT fk_sess_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_groups (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    name VARCHAR(96) NOT NULL,
    profile_scope ENUM('personal', 'business') NOT NULL DEFAULT 'business',
    created_at DATETIME(3) NOT NULL,
    CONSTRAINT fk_dg_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS devices (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    group_id CHAR(36) NULL,
    name VARCHAR(120) NOT NULL,
    platform ENUM('android', 'ios_jailbroken', 'ios_manager', 'desktop', 'modem') NOT NULL,
    os_version VARCHAR(64) NOT NULL,
    app_version VARCHAR(32) NOT NULL,
    profile_scope ENUM('personal', 'business') NOT NULL DEFAULT 'business',
    status ENUM('online', 'offline', 'paused', 'draining', 'revoked', 'safe_mode') NOT NULL DEFAULT 'offline',
    priority INT NOT NULL DEFAULT 100,
    daily_quota INT NOT NULL DEFAULT 500,
    last_seen_at DATETIME(3) NULL,
    created_at DATETIME(3) NOT NULL,
    INDEX idx_devices_tenant_status (tenant_id, status),
    CONSTRAINT fk_dev_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_dev_group FOREIGN KEY (group_id) REFERENCES device_groups(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pairing_tokens (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    scopes_json TEXT NOT NULL,
    expires_at DATETIME(3) NOT NULL,
    used_at DATETIME(3) NULL,
    created_at DATETIME(3) NOT NULL,
    CONSTRAINT fk_pt_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_sessions (
    id CHAR(36) PRIMARY KEY,
    device_id CHAR(36) NOT NULL,
    tenant_id CHAR(36) NOT NULL,
    hmac_secret_enc TEXT NOT NULL,
    key_version INT NOT NULL DEFAULT 1,
    revoked_at DATETIME(3) NULL,
    created_at DATETIME(3) NOT NULL,
    INDEX idx_ds_device (device_id),
    CONSTRAINT fk_ds_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_capabilities (
    device_id CHAR(36) PRIMARY KEY,
    can_send_sms TINYINT(1) NOT NULL DEFAULT 0,
    can_receive_sms TINYINT(1) NOT NULL DEFAULT 0,
    can_select_sim TINYINT(1) NOT NULL DEFAULT 0,
    can_delivery_report TINYINT(1) NOT NULL DEFAULT 0,
    supports_local_mode TINYINT(1) NOT NULL DEFAULT 0,
    updated_at DATETIME(3) NOT NULL,
    CONSTRAINT fk_dc_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_health (
    device_id CHAR(36) PRIMARY KEY,
    health_state VARCHAR(40) NOT NULL DEFAULT 'OFFLINE',
    battery_pct INT NULL,
    is_charging TINYINT(1) NULL,
    network_type VARCHAR(32) NULL,
    service_running TINYINT(1) NOT NULL DEFAULT 0,
    evidence_json TEXT NULL,
    reported_at DATETIME(3) NOT NULL,
    CONSTRAINT fk_dh_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sim_cards (
    id CHAR(36) PRIMARY KEY,
    device_id CHAR(36) NOT NULL,
    tenant_id CHAR(36) NOT NULL,
    app_sim_key VARCHAR(64) NOT NULL,
    slot_index INT NOT NULL DEFAULT 0,
    display_label VARCHAR(64) NOT NULL,
    carrier_name VARCHAR(64) NULL,
    is_esim TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    daily_quota INT NOT NULL DEFAULT 300,
    updated_at DATETIME(3) NOT NULL,
    UNIQUE KEY uq_sim_device_key (device_id, app_sim_key),
    CONSTRAINT fk_sim_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS contacts (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    phone_e164 VARCHAR(32) NOT NULL,
    display_name VARCHAR(120) NULL,
    created_at DATETIME(3) NOT NULL,
    UNIQUE KEY uq_contact_tenant_phone (tenant_id, phone_e164),
    CONSTRAINT fk_con_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS conversations (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    device_id CHAR(36) NOT NULL,
    profile_scope ENUM('personal', 'business') NOT NULL DEFAULT 'business',
    peer_e164 VARCHAR(32) NOT NULL,
    last_message_at DATETIME(3) NOT NULL,
    unread_count INT NOT NULL DEFAULT 0,
    is_archived TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_conv (tenant_id, device_id, peer_e164),
    CONSTRAINT fk_conv_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    direction ENUM('outbound', 'inbound') NOT NULL,
    profile_scope ENUM('personal', 'business') NOT NULL DEFAULT 'business',
    recipient_e164 VARCHAR(32) NOT NULL,
    sender_e164 VARCHAR(32) NULL,
    body_enc MEDIUMTEXT NOT NULL,
    body_sha256 CHAR(64) NOT NULL,
    encoding ENUM('GSM-7', 'UCS-2') NOT NULL DEFAULT 'GSM-7',
    segment_count INT NOT NULL DEFAULT 1,
    transport ENUM('sms') NOT NULL DEFAULT 'sms',
    state VARCHAR(32) NOT NULL,
    device_id CHAR(36) NULL,
    sim_id CHAR(36) NULL,
    client_reference VARCHAR(128) NULL,
    priority ENUM('high', 'normal', 'low') NOT NULL DEFAULT 'normal',
    expires_at DATETIME(3) NOT NULL,
    scheduled_at DATETIME(3) NULL,
    created_at DATETIME(3) NOT NULL,
    updated_at DATETIME(3) NOT NULL,
    INDEX idx_msg_tenant_state (tenant_id, state, created_at),
    CONSTRAINT fk_msg_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS message_parts (
    id CHAR(36) PRIMARY KEY,
    message_id CHAR(36) NOT NULL,
    part_index INT NOT NULL,
    state VARCHAR(32) NOT NULL,
    carrier_code VARCHAR(64) NULL,
    updated_at DATETIME(3) NOT NULL,
    UNIQUE KEY uq_msg_part (message_id, part_index),
    CONSTRAINT fk_mp_msg FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS message_queue (
    id CHAR(36) PRIMARY KEY,
    message_id CHAR(36) NOT NULL UNIQUE,
    tenant_id CHAR(36) NOT NULL,
    target_device_id CHAR(36) NULL,
    target_sim_id CHAR(36) NULL,
    priority_weight INT NOT NULL DEFAULT 50,
    available_at DATETIME(3) NOT NULL,
    leased_by_device_id CHAR(36) NULL,
    lease_token CHAR(64) NULL,
    lease_generation BIGINT NOT NULL DEFAULT 0,
    lease_expires_at DATETIME(3) NULL,
    acked_at DATETIME(3) NULL,
    attempt_count INT NOT NULL DEFAULT 0,
    INDEX idx_mq_claim (tenant_id, available_at, leased_by_device_id),
    CONSTRAINT fk_mq_msg FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS message_attempts (
    id CHAR(36) PRIMARY KEY,
    message_id CHAR(36) NOT NULL,
    device_id CHAR(36) NOT NULL,
    lease_generation BIGINT NOT NULL,
    state VARCHAR(32) NOT NULL,
    error_code VARCHAR(64) NULL,
    error_detail VARCHAR(255) NULL,
    started_at DATETIME(3) NOT NULL,
    finished_at DATETIME(3) NULL,
    INDEX idx_ma_msg (message_id),
    CONSTRAINT fk_ma_msg FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS message_events (
    id CHAR(36) PRIMARY KEY,
    message_id CHAR(36) NOT NULL,
    tenant_id CHAR(36) NOT NULL,
    actor VARCHAR(32) NOT NULL,
    from_state VARCHAR(32) NULL,
    to_state VARCHAR(32) NOT NULL,
    attempt_generation BIGINT NULL,
    metadata_json TEXT NULL,
    created_at DATETIME(3) NOT NULL,
    INDEX idx_me_msg (message_id, created_at),
    CONSTRAINT fk_me_msg FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS delivery_reports (
    id CHAR(36) PRIMARY KEY,
    message_id CHAR(36) NOT NULL,
    part_index INT NOT NULL DEFAULT 0,
    status VARCHAR(32) NOT NULL,
    raw_code VARCHAR(64) NULL,
    reported_at DATETIME(3) NOT NULL,
    CONSTRAINT fk_dr_msg FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS scheduled_messages (
    message_id CHAR(36) PRIMARY KEY,
    run_at DATETIME(3) NOT NULL,
    INDEX idx_sched_run (run_at),
    CONSTRAINT fk_sm_msg FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS templates (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    name VARCHAR(96) NOT NULL,
    body TEXT NOT NULL,
    variables_json TEXT NOT NULL,
    created_at DATETIME(3) NOT NULL,
    CONSTRAINT fk_tpl_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_clients (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    name VARCHAR(120) NOT NULL,
    scopes_json TEXT NOT NULL,
    allow_inbound_business TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME(3) NOT NULL,
    CONSTRAINT fk_ac_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_keys (
    id CHAR(36) PRIMARY KEY,
    client_id CHAR(36) NOT NULL,
    tenant_id CHAR(36) NOT NULL,
    key_prefix VARCHAR(16) NOT NULL,
    key_hash CHAR(64) NOT NULL UNIQUE,
    revoked_at DATETIME(3) NULL,
    last_used_at DATETIME(3) NULL,
    created_at DATETIME(3) NOT NULL,
    CONSTRAINT fk_ak_client FOREIGN KEY (client_id) REFERENCES api_clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS webhooks (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    url VARCHAR(512) NOT NULL,
    events_json TEXT NOT NULL,
    secret_enc TEXT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    failure_count INT NOT NULL DEFAULT 0,
    created_at DATETIME(3) NOT NULL,
    CONSTRAINT fk_wh_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS webhook_deliveries (
    id CHAR(36) PRIMARY KEY,
    webhook_id CHAR(36) NOT NULL,
    event_id CHAR(36) NOT NULL,
    event_type VARCHAR(64) NOT NULL,
    http_status INT NULL,
    response_redacted VARCHAR(512) NULL,
    attempt_count INT NOT NULL DEFAULT 0,
    next_retry_at DATETIME(3) NULL,
    delivered_at DATETIME(3) NULL,
    created_at DATETIME(3) NOT NULL,
    INDEX idx_whd_retry (next_retry_at),
    CONSTRAINT fk_whd_wh FOREIGN KEY (webhook_id) REFERENCES webhooks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS routing_rules (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    name VARCHAR(96) NOT NULL,
    profile_scope ENUM('personal', 'business') NOT NULL DEFAULT 'business',
    target_group_id CHAR(36) NULL,
    priority INT NOT NULL DEFAULT 100,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT fk_rr_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
    bucket_key VARCHAR(128) PRIMARY KEY,
    window_start DATETIME(3) NOT NULL,
    hit_count INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS consent_records (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    recipient_e164 VARCHAR(32) NOT NULL,
    purpose VARCHAR(64) NOT NULL,
    consented_at DATETIME(3) NOT NULL,
    revoked_at DATETIME(3) NULL,
    INDEX idx_cr_lookup (tenant_id, recipient_e164)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS suppression_lists (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    recipient_e164 VARCHAR(32) NOT NULL,
    reason VARCHAR(64) NOT NULL DEFAULT 'STOP',
    created_at DATETIME(3) NOT NULL,
    UNIQUE KEY uq_supp (tenant_id, recipient_e164)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    severity ENUM('info', 'warning', 'critical') NOT NULL DEFAULT 'info',
    title VARCHAR(160) NOT NULL,
    body_redacted VARCHAR(512) NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME(3) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    actor_type VARCHAR(32) NOT NULL,
    actor_id VARCHAR(64) NOT NULL,
    action VARCHAR(96) NOT NULL,
    resource_type VARCHAR(64) NOT NULL,
    resource_id VARCHAR(64) NOT NULL,
    metadata_json TEXT NULL,
    created_at DATETIME(3) NOT NULL,
    INDEX idx_al_tenant (tenant_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS system_settings (
    setting_key VARCHAR(96) PRIMARY KEY,
    setting_value TEXT NOT NULL,
    updated_at DATETIME(3) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS idempotency_records (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    idempotency_key VARCHAR(128) NOT NULL,
    payload_sha256 CHAR(64) NOT NULL,
    response_status INT NOT NULL,
    response_body MEDIUMTEXT NOT NULL,
    expires_at DATETIME(3) NOT NULL,
    UNIQUE KEY uq_idem (tenant_id, idempotency_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nonce_records (
    nonce_hash CHAR(64) PRIMARY KEY,
    device_id CHAR(36) NOT NULL,
    expires_at DATETIME(3) NOT NULL,
    INDEX idx_nonce_exp (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS key_versions (
    version INT PRIMARY KEY,
    algorithm VARCHAR(32) NOT NULL DEFAULT 'AES-256-GCM',
    created_at DATETIME(3) NOT NULL,
    retired_at DATETIME(3) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transactional_outbox (
    id CHAR(36) PRIMARY KEY,
    tenant_id CHAR(36) NOT NULL,
    event_type VARCHAR(64) NOT NULL,
    payload_json MEDIUMTEXT NOT NULL,
    dispatched_at DATETIME(3) NULL,
    created_at DATETIME(3) NOT NULL,
    INDEX idx_outbox_pending (dispatched_at, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS retention_jobs (
    id CHAR(36) PRIMARY KEY,
    data_type VARCHAR(64) NOT NULL,
    retention_days INT NOT NULL,
    last_run_at DATETIME(3) NULL,
    deleted_count INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
