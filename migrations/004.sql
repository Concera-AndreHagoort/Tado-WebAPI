CREATE TABLE IF NOT EXISTS performance_tolerances (
    tenant_id BIGINT UNSIGNED NOT NULL,
    scope ENUM('tenant','home','zone','device') NOT NULL,
    home_id VARCHAR(32) NOT NULL DEFAULT '',
    entity_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    lower_tolerance DECIMAL(4,2) NOT NULL,
    upper_tolerance DECIMAL(4,2) NOT NULL,
    PRIMARY KEY (tenant_id, scope, home_id, entity_id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS performance_tolerance_audit (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    changed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    change_json JSON NOT NULL,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
