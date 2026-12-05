# Upgrade to v0.5.28-dev

Base: v0.5.26-dev (no separate v0.5.27 artifact available). Revision 28 upgrade tool recognizes additive migration 015 and sequential 012–015. The existing tenant, provider accounts, users, monitoring samples, HAP pairings, configuration, SSL certificate and API keys remain unchanged. Do not run the fresh installer or initial setup script on an existing installation.

Before upgrading, verify the release checksums and back up the database, private config, HAP pairing files and SSL files securely. Isolate Climate Gateway web traffic/CoCoS polling except the local upgrade health probe; do not interrupt unrelated shared services. Stop the monitoring timers and wait for the corresponding oneshot services to become inactive. Leave the persistent HAP daemon running. Inspect any failed service before continuing. Use the current active installation directory and `--auto --quiesced --debug` with revision 28. The script makes its own DB backup before DDL and verifies the target schema before activation. MySQL DDL is not transactional: if migration fails, keep traffic/timers quiesced and follow the script's recovery message; do not blindly rerun or downgrade.

```bash
sha256sum -c climate-gateway-v0.5.28-dev.sha256
sha256sum -c climate-gateway-upgrade-v28.sha256
cp climate-gateway-upgrade-v28 climate-gateway-upgrade
chmod 750 climate-gateway-upgrade
systemctl stop climate-gateway-monitor.timer climate-gateway-hap-monitor.timer
systemctl is-active climate-gateway-monitor.service climate-gateway-hap-monitor.service
# Only proceed after both oneshot services are inactive and external traffic is isolated.
./climate-gateway-upgrade --auto --quiesced --debug
cd climate-gateway
./migrate.sh --check
# Resume only after successful activation and API health verification.
systemctl start climate-gateway-monitor.timer climate-gateway-hap-monitor.timer
```

Restore external traffic/CoCoS polling after successful checks. Use Advanced mode → Topology → Import including recent history if current inventory is empty. Create a physical home and group imported homes as floors. Verify current provider discovery separately. Do not reconnect or remove any provider solely because legacy dashboard counts are zero.

Acceptance pending: actual migration against Percona, topology persistence and tenant/CSRF isolation, live provider recovery, old API client regression, PWA and passkeys, fresh Debian 12/13 installation. No physical control changes were authorized. New topology is advisory and does not replace the legacy dashboard or control API. The migration is additive but downgrade requires checking compatibility and retaining a backup.
