ALTER TABLE messages
    ADD COLUMN forwarded_from_message_id VARCHAR(64) NULL AFTER reply_to_message_id,
    ADD KEY idx_messages_forwarded_from (forwarded_from_message_id),
    ADD CONSTRAINT fk_messages_forwarded_from
        FOREIGN KEY (forwarded_from_message_id) REFERENCES messages (id) ON DELETE SET NULL;
