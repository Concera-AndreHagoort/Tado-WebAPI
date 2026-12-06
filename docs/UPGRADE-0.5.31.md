# Climate Gateway 0.5.31-dev — normal upgrade

Baseline: v0.5.30-dev deployment revision 3. This release adds migration 016, an additive `provider_sync_settings` table with tenant/account ownership and a persistent upstream rate-limit deadline. Existing provider accounts, credentials, quotas, configuration defaults, history, topology and API keys are retained. The permanent release launcher and version-specific deployment hooks are included in the complete ZIP.

## Upgrade beta first

Copy `climate-gateway-v0.5.31-dev.zip` and its matching `.zip.sha256` into `/home/concera/tado/chatgpt` (not into `@fossils`). Do not extract the release ZIP. As root:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.31-dev.zip.sha256
climate-control-upgrade --target beta --version 0.5.31-dev --plan
climate-control-upgrade --target beta --version 0.5.31-dev
```

The already installed launcher supports this release. `--auto` also selects the newest eligible beta ZIP. The normal deployment takes a backup, stops target writers, applies migrations, validates the environment, and restores its previous monitoring schedule. No fresh-start or reauthorization is required. Production is not upgraded by this command. On a migration failure, follow the private deployment journal and keep the affected environment in maintenance; do not rerun fresh-start or restore an older schema blindly.

## New UI

Topology opens with the physical location tree and all devices. The tree has homes, floors, rooms, unassigned devices, and assigned devices under homes/rooms. Devices are registered from discovery, not recreated. Drag a device to a home or room; dragging an existing tree assignment moves that assignment. Dragging a device from the all-device list adds another assignment. Moving a room or floor keeps its identity and child assignments. Dropping on a peer location inserts before it; dropping on a parent appends. The room/floor editors offer keyboard/touch alternatives via a parent selector and sorting buttons. Use the duplicate action to choose whether rooms and device assignments are copied. Removing a room or unassigning a device never deletes observations or provider registration. Nonempty floors/homes must first have their child locations moved or removed.

Physical layout normalization is deterministic and is persisted on the first revision-checked physical edit. The original nodes and links are retained as `legacy_layout`. Existing room/home device relationships are converted to direct assignments. Provider zone identities remain internal; a uniquely matching room is reused, otherwise a room is created for the zone. Ambiguous former floor/installation device or measurement assignments are retained in the legacy record for review rather than silently assigned to an unrelated room. The All devices view includes a review disclosure. Existing legacy device entries without a live provider remain available. Floor properties include an optional provider-room import into that floor; existing assignments are not overwritten. The general historical import action is no longer on the main topology page. The old read API remains, and legacy writes are rejected once the physical layout has been persisted. Dashboard and CoCoS zone routes still use provider inventory; topology assignments do not grant control. Existing external measurement channels may be assigned to homes/rooms in the measurement sources disclosure.

Provider cards show remaining **Sync budget left** (green >=10%, orange >0% and <10%, red at 0%), with small `Used n / limit` text. Manage provider has a daily API request limit (1–1,000,000) and refresh interval (60–86,400 seconds), stored per account. Until explicitly saved, accounts inherit their environment's `config.php` defaults. The systemd timer checks every minute; intervals are minimum ages, not exact schedules. A local limit does not increase Tado's upstream allowance, and production and beta may share an upstream quota. UTC midnight resets the local daily accounting. Raising the local limit cannot clear a recorded upstream 429 deadline in this version. All settings saves and topology writes are transactional with audit entries.

HAP monitoring reads each configured bridge using the same operation as manual refresh, reports successful observation counts and fails explicitly for missing associations/socket or unsuccessful reads. Verify actual bridge operation on beta with a separately paired bridge or in production after validating the software. Do not copy HAP credentials or reset physical bridges merely to deploy this release. The provider UI uses an observed monitor heartbeat and timer enablement link to distinguish likely paused automatic Cloud monitoring from outdated data; this is a diagnostic hint, not a live systemd query.

## Production promotion

Only after beta validation:

```bash
climate-control-upgrade --target production --version 0.5.31-dev --plan
climate-control-upgrade --target production --version 0.5.31-dev
```

Beta always blocks physical heating-control commands. Normal upgrade preserves the selected environment's existing control setting and credentials. Do not use `--fresh-start`.
