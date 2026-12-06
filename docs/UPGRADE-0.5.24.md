# Upgrade to 0.5.24-dev

Baseline: 0.5.23-dev already installed with migration 013. Use upgrade revision 24, not 23. Migration 014 creates two tenant-scoped measurement tables; it is additive, no backfill required. Prior migrations must already be applied; upgrade earlier versions sequentially. Back up the DB and configuration and validate on staging before deployment. Ensure the application's database account has its usual read/write permissions on the new tables; DDL is applied by the MySQL administrator through the upgrade script.

1. Place release archive and revision 24 upgrade script in the usual install directory. Verify SHA256; preserve revision 23. Set the script root:www-data and mode 750.
2. Pause CoCoS/external clients and isolate Climate Gateway web traffic except local health check. Stop both climate-gateway-monitor.timer and climate-gateway-hap-monitor.timer; wait until their oneshot services are inactive. No need to stop shared Apache, PHP or MySQL.
3. Run `./climate-gateway-upgrade --auto --debug --quiesced`. Verify successful migration and health/version checks. The upgrade performs a DB/config backup. If it fails, keep traffic quiesced and inspect before retrying; DDL may be partially applied. Never blindly drop tables.
4. Verify existing login, inventory, zone forecast and API clients. Refresh browser (Ctrl+F5), open Advanced > Devices > Measurement channels. Empty catalog is expected until channels are registered. Resume timers and clients after successful checks.

No new runtime dependencies. Existing HAP credentials, API keys, monitoring, predictions and control calculations remain unchanged. The new measurement API is advisory. Live Percona migration and authenticated DB operations have not been tested in the build environment.
