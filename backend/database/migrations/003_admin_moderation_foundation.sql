ALTER TABLE users
    ADD COLUMN is_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER avatar_media_id,
    ADD COLUMN banned_at DATETIME(6) NULL AFTER is_verified,
    ADD COLUMN ban_expires_at DATETIME(6) NULL AFTER banned_at,
    ADD COLUMN ban_reason VARCHAR(500) NULL AFTER ban_expires_at,
    ADD COLUMN banned_by VARCHAR(64) NULL AFTER ban_reason,
    ADD KEY idx_users_banned (banned_at, ban_expires_at),
    ADD CONSTRAINT fk_users_banned_by FOREIGN KEY (banned_by) REFERENCES users (id) ON DELETE SET NULL;

ALTER TABLE chats
    ADD COLUMN is_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER photo_media_id,
    ADD COLUMN verified_at DATETIME(6) NULL AFTER is_verified,
    ADD COLUMN verified_by VARCHAR(64) NULL AFTER verified_at,
    ADD CONSTRAINT fk_chats_verified_by FOREIGN KEY (verified_by) REFERENCES users (id) ON DELETE SET NULL;

CREATE TABLE admin_roles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id VARCHAR(64) NOT NULL,
    role VARCHAR(32) NOT NULL,
    permissions_json JSON NULL,
    granted_by VARCHAR(64) NULL,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_admin_roles_user_role (user_id, role),
    KEY idx_admin_roles_active (user_id, revoked_at, role),
    CONSTRAINT fk_admin_roles_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_admin_roles_granted_by FOREIGN KEY (granted_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_id VARCHAR(64) NOT NULL,
    action VARCHAR(80) NOT NULL,
    target_type VARCHAR(32) NOT NULL,
    target_id VARCHAR(64) NULL,
    details_json JSON NULL,
    ip_hash CHAR(64) NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_admin_audit_actor_created (actor_id, created_at),
    KEY idx_admin_audit_target (target_type, target_id, created_at),
    CONSTRAINT fk_admin_audit_actor FOREIGN KEY (actor_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reports (
    id VARCHAR(64) NOT NULL,
    reporter_id VARCHAR(64) NOT NULL,
    target_type VARCHAR(24) NOT NULL,
    target_id VARCHAR(64) NOT NULL,
    message_id VARCHAR(64) NULL,
    reason VARCHAR(48) NOT NULL,
    details VARCHAR(1000) NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    assigned_admin_id VARCHAR(64) NULL,
    resolution_note VARCHAR(1000) NULL,
    reviewed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_reports_status_created (status, created_at),
    KEY idx_reports_reporter_created (reporter_id, created_at),
    KEY idx_reports_target (target_type, target_id),
    CONSTRAINT fk_reports_reporter FOREIGN KEY (reporter_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_reports_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE SET NULL,
    CONSTRAINT fk_reports_assignee FOREIGN KEY (assigned_admin_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_blocks (
    blocker_id VARCHAR(64) NOT NULL,
    blocked_id VARCHAR(64) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (blocker_id, blocked_id),
    KEY idx_user_blocks_blocked (blocked_id),
    CONSTRAINT fk_user_blocks_blocker FOREIGN KEY (blocker_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_user_blocks_blocked FOREIGN KEY (blocked_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
