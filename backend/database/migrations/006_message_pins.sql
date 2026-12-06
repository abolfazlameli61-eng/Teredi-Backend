CREATE TABLE chat_pins (
    chat_id VARCHAR(64) NOT NULL,
    message_id VARCHAR(64) NOT NULL,
    pinned_by VARCHAR(64) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (chat_id, message_id),
    KEY idx_chat_pins_message (message_id),
    KEY idx_chat_pins_created (chat_id, created_at),
    CONSTRAINT fk_chat_pins_chat FOREIGN KEY (chat_id) REFERENCES chats (id) ON DELETE CASCADE,
    CONSTRAINT fk_chat_pins_message FOREIGN KEY (message_id) REFERENCES messages (id) ON DELETE CASCADE,
    CONSTRAINT fk_chat_pins_user FOREIGN KEY (pinned_by) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
