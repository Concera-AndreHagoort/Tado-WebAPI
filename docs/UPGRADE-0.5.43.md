# Climate Gateway v0.5.43-dev - beta upgrade

Full data-preserving release based on v0.5.42-dev. Additive migration 020 creates tenant-scoped `device_tile_preferences` and conditionally adds `local_provider_settings.consecutive_failures`. The initial table definition in 017 also includes the new column for fresh databases; existing databases are upgraded by the conditional migration. No reset or launcher update. Leave production unchanged while testing beta.

## Install

Copy the full ZIP and checksum into the configured release source folder:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.43-dev.zip.sha256
climate-control-upgrade --auto
```

The normal target-only upgrade preserves users, provider credentials, HAP pairings, configuration, assignments and history. Do not use the historical fresh-start helper. Follow the installer recovery instructions if migration fails. Do not restore an old SQL dump automatically.

## Device views

- Devices and Topology tiles display capability-based primary readings. Cloud zone-level temperatures and targets are explicitly labeled as room readings; these are not claimed as a physical sensor observation. Fresh verified HAP readings can be displayed where supported. Missing values are not interpreted as zero.
- Open a device, then **Device tile** (administrator) to choose automatic or custom measurements, reorder by dragging or arrows, preview and save. Restore automatic mode to use defaults. Preferences are shared within the tenant, persisted by device identity, and independent between environments. Choosing tile readings does not change control, measurement collection or topology.
- Generic HTTP mappings can explicitly show or hide readings on the tile, or use automatic selection; changing only this option preserves channel identity and history. Numeric readings and mapped status values are supported; arbitrary free text remains in raw responses.
- Overview uses the shared device popup layout and larger model-specific original product-style SVG illustrations. These are not manufacturer photographs; unknown models retain a fallback icon. Topology retains its wider two-pane view.
- Homey energy tiles show current power and daily estimates when an appropriate historical midnight baseline is available. The baseline uses Amsterdam local time. If data is insufficient or a counter reset is detected, cumulative totals are shown instead. Estimates are not billing-grade totals.
- Shelly thermostat target values are included when exposed by status or the read-only thermostat configuration RPC. Unsupported readings are omitted.

## Homey P1 monitoring

The existing periodic monitor opens a WebSocket, waits for a complete checksum-valid DSMR telegram, and closes the socket. The polling budget is 20 seconds, with a bounded retry for an early connection failure/closure. A silent period longer than three seconds is no longer treated as an immediate failure. The existing per-account lock prevents overlapping monitor attempts. Provider details retain the last successful synchronization and consecutive failure count; recent readings remain visible after a transient failure. The configured interval is unchanged (minimum/default 60 seconds).

After upgrade, check the provider last-success timestamp over several monitoring intervals. Verify actual import/export and gas readings, and check that failure counts reset after recovery. Physical hardware and concurrent production/beta access remain unverified. Keep production unchanged during this test.

## Previous provider instructions

See the bundled application/docs/UPGRADE-0.5.42.md for Generic HTTP connection security, mappings and forecasts. Existing local providers, HAP and Cloud pairing procedures are unchanged.
