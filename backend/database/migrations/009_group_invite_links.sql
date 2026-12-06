CREATE TABLE group_invite_links (
    id VARCHAR(64) NOT NULL,
    chat_id VARCHAR(64) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    created_by VARCHAR(64) NOT NULL,
    max_uses INT UNSIGNED NOT NULL,
    use_count INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME(6) NOT NULL,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_group_invite_token_hash (token_hash),
    KEY idx_group_invites_chat_active (chat_id, revoked_at, expires_at),
    CONSTRAINT fk_group_invites_chat FOREIGN KEY (chat_id) REFERENCES chats (id) ON DELETE CASCADE,
    CONSTRAINT fk_group_invites_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT chk_group_invites_max_uses CHECK (max_uses BETWEEN 1 AND 500),
    CONSTRAINT chk_group_invites_use_count CHECK (use_count <= max_uses)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
