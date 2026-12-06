CREATE TABLE IF NOT EXISTS hap_connection_settings (
 tenant_id BIGINT UNSIGNED NOT NULL, account_id BIGINT UNSIGNED NOT NULL,
 bridge_id VARCHAR(17) CHARACTER SET ascii COLLATE ascii_bin NULL,
 cloud_account_id BIGINT UNSIGNED NULL, cloud_bridge_serial VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
 legacy_candidate TINYINT(1) NOT NULL DEFAULT 0,
 PRIMARY KEY(tenant_id,account_id),
 FOREIGN KEY(tenant_id,account_id) REFERENCES provider_accounts(tenant_id,account_id) ON DELETE CASCADE
) ENGINE=InnoDB;
