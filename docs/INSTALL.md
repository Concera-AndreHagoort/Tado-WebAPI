# Climate Gateway 0.5.32-dev — normal upgrade

Baseline: v0.5.31-dev. This is a complete release archive, not a reset bundle. Schema remains at revision 016. Existing data, credentials, topology, provider configuration, authorization, history and schedules are preserved by the normal upgrade path. Production remains unchanged during beta deployment.

## Upgrade beta first

Copy `climate-gateway-v0.5.32-dev.zip` and its matching checksum into `/home/concera/tado/chatgpt` (not into `@fossils`). Do not extract the application ZIP. As root:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.32-dev.zip.sha256
climate-control-upgrade --target beta --version 0.5.32-dev --plan
climate-control-upgrade --target beta --version 0.5.32-dev
```

The already installed launcher supports the release. `--auto` also selects it if it is the newest eligible archive. Do not use `--fresh-start`. If deployment fails, follow its private journal, not the reset procedure.

## Topology acceptance checks

1. Open beta Topology. Homes appear first, with Unassigned devices below them. The right pane initially contains all devices, with All, Assigned and Unassigned filters.
2. Drag a device by its grip in the right pane to a room or home. Valid targets are highlighted. Check the updated assignment in the tree. Drag a different device from Unassigned devices in the tree onto a room. Both should be saved without manual refresh.
3. Drag an existing tree assignment from one room to another. Only that assignment moves. Drag a room between floors and verify its assigned devices remain attached to it. Drop an ordinary device on a floor: it must not be assigned. A provider-reported Internet Bridge (IB01 or recognized Internet Bridge model) may be assigned to a floor, home or room. Floor editors list assigned Internet Bridges. Device/measurement assignments to ordinary floors remain prohibited except for bridges. Use the existing assignment selector as the keyboard/touch alternative.
4. Check Cloud provider paths such as `Tado-Cloud-API / Vossenhol 18 - Etage 0 / Woonkamer / Smart Thermostat RU1917459968` (illustrative, the model and serial must come from actual provider data). HAP paths list the provider/bridge and model, not an invented physical room. Multiple paths are shown when reported. Provider paths are separate from physical location assignments. Unassigned device tree rows also show provider paths where available. Devices are still deduplicated by verified serial. Unknown device types retain their raw model or Unknown device label; icons are selected automatically from the provider model.
5. Compare the shared device tiles on the Devices and Topology tabs in light and dark mode. Topology adds assignment controls and a drag handle; card styling and provider path/type labels are shared.
6. Verify topology audit entries, including floor bridge assignments, and ensure the dashboard and existing CoCoS zone API continue to work. A bridge assignment does not change pairing or heating control.

Existing layout-31 data is read directly; no forced rewrite or new migration is needed. Old legacy layout review records remain intact. Newly assigned bridges retain their provider-reported model for subsequent assignment management even when discovery is unavailable.

## Optional GitHub publication restoration

This package also contains launcher 1.2.0. The installed v1.1.0 launcher is not replaced automatically during a normal deployment. To opt in to automatic GitHub publication, verify the release checksum and extract ONLY the launcher member, then install it once:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.32-dev.zip.sha256
unzip -p climate-gateway-v0.5.32-dev.zip climate-control-upgrade > climate-control-upgrade.new
python3 ./climate-control-upgrade.new --install-command
climate-control-upgrade --launcher-version
```

The new launcher uses `/etc/climate-control/upgrade-github.conf` (root-owned, mode 0600 recommended), with the GitHub remote and branch on two separate lines. For the existing repository, if your root SSH credentials support the normal GitHub hostname:

```bash
umask 077
printf '%s\n' 'git@github.com:Concera-AndreHagoort/Tado-WebAPI.git' 'dev' > /etc/climate-control/upgrade-github.conf
chmod 600 /etc/climate-control/upgrade-github.conf
```

Use your existing trusted SSH alias if that is how GitHub authentication was configured previously. Do not add tokens or passwords to this file. Setting this file is the opt-in to publish after successful beta upgrades, including --auto. Production never publishes automatically. Use `--no-publish` for a single beta deployment without publishing. `--publish-only` can publish a selected beta archive without deployment; use this only for the desired tested release. A failed push does not undo a successful deployment. The existing repository LICENSE is retained if the release has no LICENSE. Only release application and deployment source paths are copied, not installed database/configuration/runtime state. No GitHub publication was performed during release preparation; the real SSH credentials and remote need on-host verification.

## Production promotion

Only after beta testing succeeds:

```bash
climate-control-upgrade --target production --version 0.5.32-dev --plan
climate-control-upgrade --target production --version 0.5.32-dev
```

Beta physical control remains disabled. No fresh start or reauthorization is required.
