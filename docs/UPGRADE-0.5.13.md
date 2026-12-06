# Upgrade to 0.5.13-dev

Use upgrade revision 17. Migration 010 adds `provider_accounts.enabled TINYINT(1) NOT NULL DEFAULT 1`. Existing accounts remain enabled. It does not replace or delete credentials, cache, quotas or history.

Revision 17 requires application traffic (except the local authenticated health check) to be quiesced and the monitoring timer stopped and service drained before running a migration. Do not stop the shared Apache, PHP-FPM or MySQL services. Temporarily isolate this virtual host from other clients, including external integrations and browser sessions. Record whether the timer was active before stopping it. Wait for the oneshot service to finish; `inactive` or `failed` with no running processes is acceptable.

Run `./climate-gateway-upgrade --auto --quiesced --debug` only after the above conditions are met. The utility creates a database backup and applies migration 010 using the configured MySQL administrator, validates the schema, switches the release links and reloads the web services. It must verify the expected API version. After success, restore client traffic and restart the timer if it was previously active (`systemctl start climate-gateway-monitor.timer`), then inspect the journal. For an already migrated database, normal schema-compatible upgrade handling applies.

Do not downgrade to v0.5.12 or earlier after introducing paused providers: those releases ignore the pause flag and would resume cloud calls and control. Revision 17 refuses such a downgrade. If activation fails after migration, leave traffic and monitoring quiesced, inspect the backup and logs, and recover manually. Do not drop the new column or restore a backup blindly.

A disabled account is a local pause, not a provider-side disconnect or heating-off command. Existing heating schedules, overrides and physical equipment continue independently. A provider with expired or revoked credentials may require authorization when enabled. Daily quotas and existing retry cooldowns remain enforced.
