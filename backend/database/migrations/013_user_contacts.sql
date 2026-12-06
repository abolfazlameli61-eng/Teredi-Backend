CREATE TABLE user_contacts (
    owner_id VARCHAR(64) NOT NULL,
    contact_user_id VARCHAR(64) NOT NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (owner_id, contact_user_id),
    KEY idx_user_contacts_contact_owner (contact_user_id, owner_id),
    CONSTRAINT fk_user_contacts_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_user_contacts_contact FOREIGN KEY (contact_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT chk_user_contacts_not_self CHECK (owner_id <> contact_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
