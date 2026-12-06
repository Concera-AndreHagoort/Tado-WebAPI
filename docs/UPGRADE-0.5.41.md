# Climate Gateway v0.5.41-dev - beta upgrade

Full data-preserving release based on v0.5.40-dev. Additive migration 018 for HAP connection associations. No reset or launcher update. Leave production unchanged while testing beta.

## Install

Copy the full ZIP and checksum into the configured release source folder, then run:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.41-dev.zip.sha256
climate-control-upgrade --auto
```

The normal upgrade backs up the selected environment, verifies and applies schema migrations, and checks its monitoring services. No pairing or unpairing takes place during deployment. Do not run the historical fresh-start helper on an existing installation. Follow installer recovery instructions if migration fails; do not restore an old SQL dump automatically.

## Tado Cloud and integrated HAP connections

Cloud is the primary inventory and retains account and zone membership. Open a discovered Tado Internet Bridge in Devices or Topology and select Connections. Choose an already paired HAP provider and Verify and link, or configure a new HAP connection. The server verifies the authenticated bridge manufacturer and serial number against the unique cached Cloud bridge identity. The HAP account and private pairing keys remain in their original scope; a successfully linked provider is managed from the bridge rather than displayed as another provider tile while its Cloud provider is connected. The associated HAP account is still an internal provider record. The Connections tab provides refresh, enable/disable, additional controller authorization and explicit unpairing.

Migration 018 creates association records for existing HAP providers; their next successful monitoring read can automatically link a uniquely verified Tado bridge. Non-matching or ambiguous bridges stay standalone. No pairing credentials or topology nodes are deleted. Previously merged standalone serials now get scoped identities; old assigned device records remain intact but may appear unavailable, and their assignments may need manual review/reassignment. Do not assume that a same-named room identifies the same device.

Verified Tado accessories match within the linked Cloud account by manufacturer and unique serial. For an unambiguous single-device zone, fresh local temperature/humidity can replace older or unavailable Cloud values; more recent valid Cloud values take precedence. Source and timestamp are retained, and local readings expire after 300 seconds. Cloud heating demand is not synthesized from HAP activity. Other HAP fields are exposed as supplemental device/zone data, not substituted for Cloud controls or schedules. Cloud connectivity/control is independent from local measurement freshness. Historical Cloud monitoring remains unchanged; automatic HAP-backed trend persistence and generalized per-field fallback require further work. Multi-device zone measurement selection and accessory-level manual matching are not included.

## Standalone HAP

Providers > Add provider supports generic HAP discovery, not only Tado. New standalone providers are isolated by their provider, bridge and accessory identity; a shared serial alone never merges with Cloud. This version only interprets supported climate and battery characteristics, not all HomeKit device types. Use the existing additional-controller enrollment flow if already paired. It requires a compatible administrator environment; the approved controller is not an administrator. Physical access and firmware support must be verified. Never reset a working production bridge just to test beta. Explicit unpair requires risk acknowledgement; removing the last administrator can remove ALL pairings. Local credentials are retained on unconfirmed failure.

## Guided provider setup

The provider selection and setup dialogs include locally bundled schematic illustrations, expandable setup instructions and manufacturer help links where available. These are original illustrations, not official product photos or screenshots. Tado Cloud uses its authorization flow. Homey and Shelly use the existing connection test before registration. HAP requires authenticated pairing before its measurements can be read. Exact menu labels and capabilities depend on firmware.

Homey Energy Dongle and Shelly Local API are unchanged from v0.5.40: read-only local P1 and RPC collectors, periodic sampling, history and topology assignments. See docs/UPGRADE-0.5.40.md in the application for connection requirements. Advanced heating/energy correlation remains deferred.

## Acceptance on beta

Check the monitor journal for HAP reads and associations, and inspect provider and Internet Bridge Connections views. Compare fresh temperature/humidity against actual devices, then test a controlled loss of Cloud connectivity without disconnecting the account. Verify standalone devices remain distinct and inspect previous assignments before changing any. Confirm that HAP enrollment/unpairing remains safe on suitable test hardware. The live MySQL migration, real HomeKit communication and physical devices were not tested in this build environment.

Generic HTTP API provider (GET/POST, JSON/XML, response field mapping) is planned for v0.5.42-dev and is not included in this archive.
