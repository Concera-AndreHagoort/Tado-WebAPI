CREATE TABLE IF NOT EXISTS provider_raw_snapshots (
 tenant_id BIGINT UNSIGNED NOT NULL, account_id BIGINT UNSIGNED NOT NULL,
 observed_at BIGINT UNSIGNED NOT NULL, payload MEDIUMTEXT NOT NULL, forecasts_json MEDIUMTEXT NULL,
 PRIMARY KEY(tenant_id,account_id),
 FOREIGN KEY(tenant_id,account_id) REFERENCES provider_accounts(tenant_id,account_id) ON DELETE CASCADE
) ENGINE=InnoDB;
