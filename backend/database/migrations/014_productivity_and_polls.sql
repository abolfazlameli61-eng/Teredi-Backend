ALTER TABLE messages
    ADD COLUMN media_group_id CHAR(32) NULL AFTER media_id,
    ADD KEY idx_messages_media_group (chat_id, media_group_id, created_at, id);

CREATE TABLE user_saved_chats (
    user_id VARCHAR(64) NOT NULL,
    chat_id VARCHAR(64) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_user_saved_chat (chat_id),
    CONSTRAINT fk_user_saved_chat_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_user_saved_chat_chat FOREIGN KEY (chat_id) REFERENCES chats (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE chat_drafts (
    user_id VARCHAR(64) NOT NULL,
    chat_id VARCHAR(64) NOT NULL,
    body TEXT NOT NULL,
    reply_to_message_id VARCHAR(64) NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (user_id, chat_id),
    KEY idx_chat_drafts_updated (user_id, updated_at),
    CONSTRAINT fk_chat_drafts_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_chat_drafts_chat FOREIGN KEY (chat_id) REFERENCES chats (id) ON DELETE CASCADE,
    CONSTRAINT fk_chat_drafts_reply FOREIGN KEY (reply_to_message_id) REFERENCES messages (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE polls (
    id CHAR(32) NOT NULL,
    message_id VARCHAR(64) NOT NULL,
    question VARCHAR(300) NOT NULL,
    is_anonymous TINYINT(1) NOT NULL DEFAULT 1,
    allows_multiple TINYINT(1) NOT NULL DEFAULT 0,
    closes_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_polls_message (message_id),
    CONSTRAINT fk_polls_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE poll_options (
    id CHAR(32) NOT NULL,
    poll_id CHAR(32) NOT NULL,
    option_text VARCHAR(100) NOT NULL,
    position SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_poll_option_position (poll_id, position),
    UNIQUE KEY uq_poll_option_poll_id (poll_id, id),
    CONSTRAINT fk_poll_options_poll FOREIGN KEY (poll_id) REFERENCES polls (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE poll_votes (
    poll_id CHAR(32) NOT NULL,
    option_id CHAR(32) NOT NULL,
    user_id VARCHAR(64) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (poll_id, option_id, user_id),
    KEY idx_poll_votes_user (poll_id, user_id),
    CONSTRAINT fk_poll_votes_option FOREIGN KEY (poll_id, option_id) REFERENCES poll_options (poll_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_poll_votes_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
