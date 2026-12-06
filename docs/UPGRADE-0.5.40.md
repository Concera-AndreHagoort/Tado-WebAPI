# Climate Gateway v0.5.40-dev - beta upgrade

Experimental local providers and HAP pairing management. Based on v0.5.39-dev. Full release, additive schema migration 017. No fresh start or launcher update. Keep production unchanged during beta validation.

## Install

Copy ZIP and SHA256 into `/home/concera/tado/chatgpt` and run:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.40-dev.zip.sha256
climate-control-upgrade --auto
```

The existing installer backs up the selected database and applies required migrations. It provisions the monitoring infrastructure and HAP automatically. Existing provider authorization, pairing stores, topology and measurements are preserved. Never run the fresh-start helper on existing environments. On migration failure follow the deployment recovery output; do not restore an old SQL dump automatically.

## Homey Energy Dongle P1

Enable Local API in the Homey app, then Providers > Add provider > Homey Energy Dongle. Enter a private IPv4 address or LAN hostname, port 80 by default, and interval (minimum 60 seconds). Test connection and add. The monitor opens a bounded WebSocket connection to `/ws`, reads one checksum-valid DSMR telegram, and closes it. This is periodic sampling, not continuous streaming. Subsequent monitor runs reconnect. Gas readings retain their meter timestamps. Electricity imports/exports, tariff counters, phase data and gas are collected when present. Assign the meter to a HOME. Concurrent connections depend on firmware; test beta without disrupting other clients.

## Shelly Wall Display X1 / XL

Providers > Add provider > Shelly Local API. Enter LAN address and optional admin password. The collector reads Shelly.GetDeviceInfo and Shelly.GetStatus using HTTP JSON-RPC, optionally digest authenticated. It records only recognized, valid exposed measurements; XL does not have onboard temperature/humidity sensors. External sensors are supported only if valid readings are exposed in the supported status components. Assign the device to a home or room. No relay, thermostat or configuration writes are performed. Credentials are encrypted with the existing environment key.

Local devices appear in Devices and Topology for administrator browser sessions. The device popup displays available measurements and history from the existing measurement channels (last 24 hours view, recorded cumulative increase). The existing measurement-channel endpoints provide access to samples. The dashboard remains provider-home based; automated energy/heating correlation, per-room energy estimates, advanced charts and cost analysis are not implemented. Total gas may include hot water/cooking. No rate estimation from gas counters in this version. Local provider deletion is not exposed; disable retains history.

## HAP enrollment and unpairing

Do not reset or unpair production to enroll beta. To enroll against an already paired Tado bridge, the administrator controller must support Add Pairing; for the Climate Gateway workflow it must also run v0.5.40-dev. Do not promote production until beta has been validated. In beta choose Enroll controller on the discovered paired bridge, copy its public enrollment request to the administrator environment's Authorize controller action, and paste the public approval back into beta. Private controller keys stay in their own environment. The new controller receives the regular User role, not Administrator; this role alone does not enforce read-only, but the application exposes no HAP accessory writes. Physical bridge firmware/session support requires verification. A failed completion after authorization can leave a registered controller on the bridge; retain the pending key and retry, do not reset.

For explicit unpairing, expand the HAP provider and choose Unpair. Read the warning, check acknowledgement, then confirm. Removing the last administrator can remove ALL pairings, including Apple Home and other environments. Local pairing credentials are retained if the removal fails or cannot be confirmed. A successful response removes this environment's local credentials and disables its provider; measurements and topology are retained. The unpaired provider remains listed; re-enrollment creates a new provider account. There is no automatic unpairing during upgrade.

## Verification

Check `systemctl status climate-control-beta-hap.service --no-pager` and `systemctl list-timers --all 'climate-control-*' --no-pager`. Add and test the P1 and Shelly providers, verify values against the native apps, observe history across multiple synchronization intervals, test reconnects, and verify topology assignments. Validate real HAP controller enrollment on suitable hardware before testing unpair; avoid removing a production administrator. Physical HAP, Homey and Shelly connections and live migration have not been tested in the build environment.
