CREATE TABLE IF NOT EXISTS provider_accounts (
 tenant_id BIGINT UNSIGNED NOT NULL, account_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(150) NOT NULL DEFAULT 'Tado', token_box TEXT NULL,
 expires_at BIGINT NOT NULL DEFAULT 0, pending_box TEXT NULL, pending_until BIGINT NOT NULL DEFAULT 0,
 next_poll BIGINT NOT NULL DEFAULT 0, poll_interval INT NOT NULL DEFAULT 5,
 cache_json MEDIUMTEXT NULL, cache_at BIGINT NOT NULL DEFAULT 0, quota_day DATE NULL, quota_used INT NOT NULL DEFAULT 0,
 PRIMARY KEY (tenant_id,account_id), FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
INSERT INTO provider_accounts (tenant_id,account_id,name,token_box,expires_at,pending_box,pending_until,next_poll,poll_interval,cache_json,cache_at,quota_day,quota_used)
 SELECT tenant_id,1,'Tado',token_box,expires_at,pending_box,pending_until,next_poll,poll_interval,cache_json,cache_at,quota_day,quota_used FROM tado_accounts
 ON DUPLICATE KEY UPDATE account_id=provider_accounts.account_id;
CREATE TABLE IF NOT EXISTS user_hidden_homes (
 user_id BIGINT UNSIGNED NOT NULL, home_id VARCHAR(32) NOT NULL,
 PRIMARY KEY (user_id,home_id), FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS monitoring_home_samples (
 tenant_id BIGINT UNSIGNED NOT NULL, home_id VARCHAR(32) NOT NULL, observed_at BIGINT UNSIGNED NOT NULL, inventory_json MEDIUMTEXT NOT NULL,
 PRIMARY KEY (tenant_id,home_id,observed_at), FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
INSERT INTO audit_events (tenant_id,home_id,entity_scope,entity_id,observed_at,event_at,action,outcome,origin,actor_id,command_id,confidence,evidence,after_json)
 SELECT c.tenant_id,CASE WHEN c.zone_id REGEXP '^tado_gen1:[0-9]+:[0-9]+$' THEN SUBSTRING_INDEX(SUBSTRING_INDEX(c.zone_id,':',2),':',-1) ELSE '' END,
 CASE WHEN c.zone_id REGEXP '^tado_gen1:[0-9]+:[0-9]+$' THEN 'zone' ELSE 'simulator' END,c.zone_id,c.requested_at,c.requested_at,'command_intent','requested','unknown',c.user_id,c.id,'unknown','legacy_command',CASE WHEN JSON_VALID(c.command_json) THEN c.command_json ELSE NULL END
 FROM control_commands c WHERE NOT EXISTS (SELECT 1 FROM audit_events a WHERE a.tenant_id=c.tenant_id AND a.command_id=c.id);
INSERT INTO audit_events (tenant_id,home_id,entity_scope,entity_id,observed_at,event_at,action,outcome,origin,actor_id,tolerance_id,confidence,evidence,before_json,after_json)
 SELECT t.tenant_id,COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.change_json,'$.home')),''),COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.change_json,'$.scope')),'tenant'),COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.change_json,'$.id')),''),UNIX_TIMESTAMP(t.changed_at),UNIX_TIMESTAMP(t.changed_at),CASE WHEN JSON_TYPE(JSON_EXTRACT(t.change_json,'$.after'))='NULL' THEN 'tolerance_reset' ELSE 'tolerance_save' END,'applied','unknown',t.user_id,t.id,'unknown','legacy_tolerance',JSON_EXTRACT(t.change_json,'$.before'),JSON_EXTRACT(t.change_json,'$.after')
 FROM performance_tolerance_audit t WHERE NOT EXISTS (SELECT 1 FROM audit_events a WHERE a.tenant_id=t.tenant_id AND a.tolerance_id=t.id);
CREATE TABLE IF NOT EXISTS audit_device_baselines (
 tenant_id BIGINT UNSIGNED NOT NULL, home_id VARCHAR(32) NOT NULL, device_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 observed_at BIGINT UNSIGNED NOT NULL, state_json JSON NOT NULL,
 PRIMARY KEY (tenant_id,home_id,device_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS audit_event_zones (
 event_id BIGINT UNSIGNED NOT NULL, zone_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 PRIMARY KEY (event_id,zone_id), FOREIGN KEY (event_id) REFERENCES audit_events(id) ON DELETE CASCADE
) ENGINE=InnoDB;
