CREATE TABLE IF NOT EXISTS browser_sessions (
    token_hash CHAR(64) PRIMARY KEY,
    api_key_id BIGINT UNSIGNED NOT NULL,
    expires_at BIGINT UNSIGNED NOT NULL,
    last_seen BIGINT UNSIGNED NOT NULL,
    INDEX (expires_at),
    FOREIGN KEY (api_key_id) REFERENCES api_keys(id) ON DELETE CASCADE
) ENGINE=InnoDB;
