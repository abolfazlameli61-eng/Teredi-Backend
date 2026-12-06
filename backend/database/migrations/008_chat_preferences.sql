ALTER TABLE chat_members
    ADD COLUMN archived_at DATETIME(6) NULL AFTER muted_until,
    ADD COLUMN pinned_at DATETIME(6) NULL AFTER archived_at,
    ADD KEY idx_chat_members_user_pinned (user_id, pinned_at, chat_id),
    ADD KEY idx_chat_members_user_archived (user_id, archived_at, chat_id);
