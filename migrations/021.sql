CREATE TABLE IF NOT EXISTS room_control_settings (
 tenant_id BIGINT UNSIGNED NOT NULL,
 room_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision BIGINT UNSIGNED NOT NULL,
 settings_json JSON NOT NULL,
 sync_json JSON NOT NULL,
 PRIMARY KEY(tenant_id,room_id),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS room_control_samples (
 tenant_id BIGINT UNSIGNED NOT NULL,
 room_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 observed_at BIGINT UNSIGNED NOT NULL,
 sample_json JSON NOT NULL,
 PRIMARY KEY(tenant_id,room_id,observed_at),
 KEY room_sample_retention(tenant_id,observed_at),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB;
