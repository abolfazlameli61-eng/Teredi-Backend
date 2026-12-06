ALTER TABLE chats
    ADD COLUMN members_can_send_messages TINYINT(1) NOT NULL DEFAULT 1,
    ADD COLUMN members_can_send_media TINYINT(1) NOT NULL DEFAULT 1;
