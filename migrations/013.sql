CREATE TABLE IF NOT EXISTS user_account_state (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    enabled BOOLEAN NOT NULL DEFAULT TRUE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS account_sessions (
    token_hash CHAR(64) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    expires_at BIGINT UNSIGNED NOT NULL,
    last_seen BIGINT UNSIGNED NOT NULL,
    INDEX (expires_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS account_login_limits (
    scope_hash CHAR(64) PRIMARY KEY,
    window_at BIGINT UNSIGNED NOT NULL,
    attempts INT UNSIGNED NOT NULL,
    INDEX (window_at)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS passkey_user_handles (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    user_handle BINARY(32) NOT NULL UNIQUE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS user_passkeys (
    credential_hash CHAR(64) PRIMARY KEY,
    credential_id VARBINARY(1023) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    rp_id VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    public_key TEXT NOT NULL,
    signature_counter INT UNSIGNED NOT NULL DEFAULT 0,
    name VARCHAR(80) NOT NULL,
    created_at BIGINT UNSIGNED NOT NULL,
    last_used_at BIGINT UNSIGNED NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS passkey_challenges (
    token_hash CHAR(64) PRIMARY KEY,
    challenge VARBINARY(64) NOT NULL,
    purpose ENUM('create','get') NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    session_hash CHAR(64) NULL,
    credential_version CHAR(64) NULL,
    origin VARCHAR(300) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    name VARCHAR(80) NULL,
    expires_at BIGINT UNSIGNED NOT NULL,
    INDEX(expires_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
