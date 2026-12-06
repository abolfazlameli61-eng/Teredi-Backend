CREATE TABLE message_reactions (
    message_id VARCHAR(64) NOT NULL,
    user_id VARCHAR(64) NOT NULL,
    emoji VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (message_id, user_id, emoji),
    KEY idx_message_reactions_message_emoji (message_id, emoji),
    KEY idx_message_reactions_user_created (user_id, created_at),
    CONSTRAINT fk_message_reactions_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE,
    CONSTRAINT fk_message_reactions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
