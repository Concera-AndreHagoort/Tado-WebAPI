CREATE TABLE IF NOT EXISTS monitoring_samples (
    tenant_id BIGINT UNSIGNED NOT NULL,
    observed_at BIGINT UNSIGNED NOT NULL,
    inventory_json MEDIUMTEXT NOT NULL,
    PRIMARY KEY (tenant_id, observed_at),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
