# Inventory protection and local devices

## Cloud discovery

Discovery now rejects a response that has no usable zones or devices, omits a previously populated home, or empties the zones or devices of a previously populated home. Validation happens before cache, timestamps, monitoring history and audit baselines are updated. The previous cache retains its original observation times. The provider reports **Incomplete discovery** and explains the rejected response.

A legitimately empty additional home is allowed when another home has usable inventory. Deliberately removing a previously populated home requires checking the Cloud account and home membership before explicitly resetting that account's connection. The protection intentionally does not silently accept the disappearance.

An already-empty cache cannot reconstruct missing Cloud membership. Old monitoring samples remain available for explicit **historical topology import**, which copies identity and names only. They are never presented as current readings or used to invent provider authorization or control permission. Older monitoring samples do not identify their reporting Cloud account, so the gateway does not enforce one account's history against another account. New samples include the reporting `account_id` for diagnostics.

For an empty cache, verify the expected homes in the Tado account used for authorization. A provider response or corrected authorization is needed to restore current Cloud inventory; installing this release alone does not establish why membership changed.

## Local devices

Authenticated administrators can see **Local HAP discovery** on Devices even when no Cloud devices are available. Devices are deduplicated by serial number. Each reporting bridge retains its own timestamp and missing flag; a missing entry on one bridge does not hide a recent entry on another. Display values use the freshest nonmissing observation, with observations older than five minutes marked unavailable or last known. Reporting bridges are observations, not proof of radio pairing or Cloud home membership.

Configured topology names and locations appear beside serial numbers. Local entries remain read-only and do not alter the existing CoCoS `/homes`, `/zones`, or `/devices` API responses. The separate **Local recent** count does not claim Cloud connectivity.

## Topology audit

Every topology write stores a revision transition, operation, changed nodes and assignments, authenticated actor and peer IP in the same transaction. An audit failure rolls back the topology change. Events are available under the **Topology configuration** audit filter. They are global configuration events; a filter for a particular Cloud home does not include them.

## Regression checks

Run the PHP files in `tests/`, `node tests/integration/local_discovery.js`, and the existing frontend scripts. `tests/integration/topology.php` verifies real database rollback after an injected audit failure. It requires an explicitly named, empty disposable `climate_gateway_test_*` MySQL-compatible database and permission to create a test trigger. It must not be pointed at the installed gateway database.
