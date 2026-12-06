CREATE TABLE IF NOT EXISTS audit_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    home_id VARCHAR(32) NOT NULL DEFAULT '',
    entity_scope VARCHAR(16) NOT NULL,
    entity_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    observed_at BIGINT UNSIGNED NOT NULL,
    event_at BIGINT UNSIGNED NULL,
    action VARCHAR(32) NOT NULL,
    outcome VARCHAR(24) NOT NULL,
    origin VARCHAR(32) NOT NULL,
    actor_id BIGINT UNSIGNED NULL,
    api_key_id BIGINT UNSIGNED NULL,
    ip_address VARCHAR(45) NULL,
    command_id BIGINT UNSIGNED NULL,
    tolerance_id BIGINT UNSIGNED NULL,
    confidence VARCHAR(24) NOT NULL,
    evidence VARCHAR(100) NOT NULL,
    before_json JSON NULL,
    after_json JSON NULL,
    INDEX audit_tenant_time (tenant_id, observed_at, id),
    INDEX audit_entity_time (tenant_id, home_id, entity_scope, entity_id, observed_at),
    INDEX audit_command (tenant_id, command_id, action),
    UNIQUE KEY audit_command_action (tenant_id, command_id, action),
    UNIQUE KEY audit_tolerance (tenant_id, tolerance_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS audit_zone_baselines (
    tenant_id BIGINT UNSIGNED NOT NULL,
    home_id VARCHAR(32) NOT NULL,
    zone_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    observed_at BIGINT UNSIGNED NOT NULL,
    settings_json JSON NULL,
    PRIMARY KEY (tenant_id, home_id, zone_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS audit_event_devices (
    event_id BIGINT UNSIGNED NOT NULL,
    device_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (event_id, device_id),
    FOREIGN KEY (event_id) REFERENCES audit_events(id) ON DELETE CASCADE
) ENGINE=InnoDB;
