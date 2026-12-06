CREATE TABLE IF NOT EXISTS device_climate_samples (
 tenant_id BIGINT UNSIGNED NOT NULL,
 device_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 observed_at BIGINT UNSIGNED NOT NULL,
 sample_json JSON NOT NULL,
 PRIMARY KEY(tenant_id,device_key,observed_at),
 KEY device_climate_retention(tenant_id,observed_at),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB;
