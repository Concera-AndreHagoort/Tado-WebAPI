CREATE TABLE IF NOT EXISTS local_provider_settings (
 tenant_id BIGINT UNSIGNED NOT NULL, account_id BIGINT UNSIGNED NOT NULL,
 kind VARCHAR(16) NOT NULL, host VARCHAR(253) NOT NULL, port SMALLINT UNSIGNED NOT NULL,
 device_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 model VARCHAR(150) NOT NULL, credential_box TEXT NULL, interval_seconds INT UNSIGNED NOT NULL DEFAULT 60,
 last_attempt BIGINT UNSIGNED NOT NULL DEFAULT 0, last_success BIGINT UNSIGNED NOT NULL DEFAULT 0, last_error VARCHAR(255) NULL, consecutive_failures INT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(tenant_id,account_id), UNIQUE KEY local_device(tenant_id,device_key),
 FOREIGN KEY(tenant_id,account_id) REFERENCES provider_accounts(tenant_id,account_id) ON DELETE CASCADE
) ENGINE=InnoDB;
