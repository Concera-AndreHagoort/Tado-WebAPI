ALTER TABLE provider_accounts ADD COLUMN connection_type VARCHAR(5) NOT NULL DEFAULT 'cloud', ADD COLUMN hap_bridge_id VARCHAR(17) NULL, ADD UNIQUE KEY uq_tenant_hap_bridge (tenant_id,hap_bridge_id);
