# Upgrade to 0.4.3-dev

Back up the existing release and database; use the existing upgrade utility (revision 6). No new migration is needed from 0.4.2-dev. Run `./migrate.sh --check` before activation.

All discovered heating zones in the authenticated tenant are controllable by admins/operators by default; offline zones remain blocked. The old `physical_control.allowed_zones` setting is ignored. To prevent any physical writes, set `physical_control.enabled` to boolean `false` BEFORE activating this release. To enable writes, omit the setting or set it to boolean `true`. Remove the obsolete allowlist when convenient. Existing configuration otherwise remains compatible.

Devices are read-only: Overview, Trend, Performance and Audit remain; Configuration is hidden and direct device tolerance writes are rejected. Historical device tolerances still apply to reports and are preserved. Home/tenant tolerance settings remain editable from room configuration. No device-specific provider commands are introduced.

Verify authorized zone controls, unauthorized roles, global disable, offline handling, device popup navigation and direct API rejection in a test environment before accepting. Roll back by selecting 0.4.2-dev; its old allowlist behavior returns.
