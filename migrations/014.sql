CREATE TABLE IF NOT EXISTS measurement_channels (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 device_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 component_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 name VARCHAR(150) NOT NULL,
 quantity VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 max_age_seconds INT UNSIGNED NOT NULL DEFAULT 300,
 zone_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
 measurement_role VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
 priority SMALLINT UNSIGNED NOT NULL DEFAULT 200,
 latest_value DOUBLE NULL,
 observed_at BIGINT UNSIGNED NULL,
 received_at BIGINT UNSIGNED NULL,
 UNIQUE KEY uq_measurement_channel(tenant_id,provider,device_key,component_key),
 KEY zone_sources(tenant_id,zone_id,measurement_role,priority),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS measurement_samples (
 channel_id BIGINT UNSIGNED NOT NULL,
 observed_at BIGINT UNSIGNED NOT NULL,
 `value` DOUBLE NOT NULL,
 received_at BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY(channel_id,observed_at),
 FOREIGN KEY(channel_id) REFERENCES measurement_channels(id) ON DELETE CASCADE
) ENGINE=InnoDB;
