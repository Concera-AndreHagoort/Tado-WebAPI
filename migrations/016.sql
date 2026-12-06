CREATE TABLE IF NOT EXISTS provider_sync_settings (
 tenant_id BIGINT UNSIGNED NOT NULL,
 account_id BIGINT UNSIGNED NOT NULL,
 daily_request_limit INT UNSIGNED NULL,
 minimum_refresh_interval INT UNSIGNED NULL,
 rate_limited_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(tenant_id,account_id),
 FOREIGN KEY(tenant_id,account_id) REFERENCES provider_accounts(tenant_id,account_id) ON DELETE CASCADE
) ENGINE=InnoDB;
