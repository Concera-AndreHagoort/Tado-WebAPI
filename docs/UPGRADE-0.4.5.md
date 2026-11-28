# Upgrade to 0.4.5-dev

Back up configuration and database and verify the archive checksum. Use the existing revision 7 upgrade utility to select the release. Migration 008 must already be present; no additional migrations, grants or configuration changes are required. Existing database records, monitoring history and audit records are preserved. The previous release remains the rollback target.

## Sensor values

A numeric temperature or humidity reading in the local provider cache remains visible even if its measurement timestamp is hours old. Offline and unknown readings are italic/muted and include measurement and connection information in a tooltip; missing values remain a dash. If the provider omits a reading from the current snapshot, this release does not retrieve a value from historical samples. Device sensor values are not invented from room readings. Provider polling and cache refresh limits are unchanged.

Historical reporting now accepts unchanged readings in repeated successful online snapshots, even when the source measurement timestamp is older than 15 minutes. Missing or future timestamps, offline/unknown readings and observation gaps over 180 seconds remain excluded from credited KPI time; heating OFF and low comfort targets retain their existing exclusions. This changes calculated historical coverage/TIR without modifying stored observations. A fresh observation is evidence of what the provider reported, not proof of a new physical sensor measurement.

## Public API

See API_GUIDE.md for the list/detail endpoints and validated physical zone commands. Existing numeric simulator IDs and responses are no longer used in public zone routes; update any simulator clients. The real provider-qualified IDs are returned by GET /api/v1/zones and GET /api/v1/devices. The original PUT /api/v1/control remains available. Devices are read-only.

## Acceptance

1. After activation, verify dashboard and popup show available online readings older than 15 minutes. Check offline display and actual missing values, and compare with cached inventory.
2. Use API Explorer to list zones/devices, fetch a zone or device by its returned ID, and confirm no demo room appears. Check a nonexistent ID returns 404 and use separate tenant/viewer credentials in a test installation to verify access restrictions.
3. In an isolated test environment, test zone setpoint/mode requests and existing control endpoint, verifying audit, authorization and frontend synchronization. Do not send test commands to production equipment.
4. Check historical trends and coverage/TIR for a stable-temperature period and ensure gaps and offline periods remain excluded. Verify local read requests do not increase provider quota usage.
