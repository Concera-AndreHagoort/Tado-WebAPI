CREATE TABLE IF NOT EXISTS device_tile_preferences (
 tenant_id BIGINT UNSIGNED NOT NULL,
 device_key VARCHAR(300) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
 measurement_keys TEXT NOT NULL,
 PRIMARY KEY(tenant_id,device_key),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB;
