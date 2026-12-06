CREATE TABLE channels (
    chat_id VARCHAR(64) NOT NULL,
    username VARCHAR(32) NULL,
    about VARCHAR(255) NOT NULL DEFAULT '',
    visibility VARCHAR(16) NOT NULL DEFAULT 'private',
    linked_discussion_chat_id VARCHAR(64) NULL,
    allow_reactions TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (chat_id),
    UNIQUE KEY uq_channels_username (username),
    KEY idx_channels_visibility_created (visibility, created_at),
    CONSTRAINT fk_channels_chat FOREIGN KEY (chat_id) REFERENCES chats (id) ON DELETE CASCADE,
    CONSTRAINT fk_channels_discussion FOREIGN KEY (linked_discussion_chat_id) REFERENCES chats (id) ON DELETE SET NULL,
    CONSTRAINT chk_channels_visibility CHECK (visibility IN ('public', 'private'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE channel_admin_permissions (
    chat_id VARCHAR(64) NOT NULL,
    user_id VARCHAR(64) NOT NULL,
    can_post TINYINT(1) NOT NULL DEFAULT 1,
    can_edit_posts TINYINT(1) NOT NULL DEFAULT 1,
    can_delete_posts TINYINT(1) NOT NULL DEFAULT 1,
    can_manage_members TINYINT(1) NOT NULL DEFAULT 0,
    can_manage_info TINYINT(1) NOT NULL DEFAULT 0,
    can_invite TINYINT(1) NOT NULL DEFAULT 1,
    granted_by VARCHAR(64) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (chat_id, user_id),
    CONSTRAINT fk_channel_admin_perm_chat FOREIGN KEY (chat_id, user_id) REFERENCES chat_members (chat_id, user_id) ON DELETE CASCADE,
    CONSTRAINT fk_channel_admin_perm_grantor FOREIGN KEY (granted_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE channel_invite_links (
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
    UNIQUE KEY uq_channel_invite_token_hash (token_hash),
    KEY idx_channel_invites_chat_active (chat_id, revoked_at, expires_at),
    CONSTRAINT fk_channel_invites_chat FOREIGN KEY (chat_id) REFERENCES channels (chat_id) ON DELETE CASCADE,
    CONSTRAINT fk_channel_invites_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT chk_channel_invites_max_uses CHECK (max_uses BETWEEN 1 AND 50000),
    CONSTRAINT chk_channel_invites_use_count CHECK (use_count <= max_uses)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE channel_post_views (
    message_id VARCHAR(64) NOT NULL,
    user_id VARCHAR(64) NOT NULL,
    first_viewed_at DATETIME(6) NOT NULL,
    PRIMARY KEY (message_id, user_id),
    KEY idx_channel_views_user (user_id, first_viewed_at),
    CONSTRAINT fk_channel_views_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE,
    CONSTRAINT fk_channel_views_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE channel_bans (
    chat_id VARCHAR(64) NOT NULL,
    user_id VARCHAR(64) NOT NULL,
    banned_by VARCHAR(64) NOT NULL,
    reason VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME(6) NOT NULL,
    expires_at DATETIME(6) NULL,
    revoked_at DATETIME(6) NULL,
    PRIMARY KEY (chat_id, user_id),
    KEY idx_channel_bans_active (chat_id, revoked_at, expires_at),
    CONSTRAINT fk_channel_bans_channel FOREIGN KEY (chat_id) REFERENCES channels (chat_id) ON DELETE CASCADE,
    CONSTRAINT fk_channel_bans_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_channel_bans_actor FOREIGN KEY (banned_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
