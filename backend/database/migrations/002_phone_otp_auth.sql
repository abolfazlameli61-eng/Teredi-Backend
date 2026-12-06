ALTER TABLE users
    MODIFY password_hash VARCHAR(255) NULL,
    ADD COLUMN phone_verified_at DATETIME(6) NULL AFTER phone;

CREATE TABLE otp_challenges (
    id VARCHAR(64) NOT NULL,
    phone VARCHAR(32) NOT NULL,
    phone_hash CHAR(64) NOT NULL,
    provider_reference VARCHAR(128) NULL,
    ip_hash CHAR(64) NOT NULL,
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME(6) NOT NULL,
    consumed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_otp_provider_reference (provider_reference),
    KEY idx_otp_phone_created (phone_hash, created_at),
    KEY idx_otp_ip_created (ip_hash, created_at),
    KEY idx_otp_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_rate_limits (
    bucket_hash CHAR(64) NOT NULL,
    hit_count INT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (bucket_hash),
    KEY idx_auth_rate_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
