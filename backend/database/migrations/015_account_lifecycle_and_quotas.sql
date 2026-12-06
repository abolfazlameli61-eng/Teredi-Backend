ALTER TABLE users
    ADD COLUMN deleted_at DATETIME(6) NULL,
    ADD COLUMN storage_quota_bytes BIGINT UNSIGNED NOT NULL DEFAULT 1073741824;

CREATE TABLE user_rate_limits (
    user_id VARCHAR(64) NOT NULL,
    bucket VARCHAR(64) NOT NULL,
    window_started_at DATETIME(6) NOT NULL,
    hit_count INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, bucket),
    KEY idx_user_rate_limits_window (window_started_at),
    CONSTRAINT fk_user_rate_limits_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
