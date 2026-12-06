# Climate Gateway 0.5.35-dev - normal upgrade

Full data-preserving release based on v0.5.34-dev. Schema remains 016. Do not reset the installation or databases. No launcher update is required.

## Upgrade beta

Copy the full ZIP and checksum into `/home/concera/tado/chatgpt`:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.35-dev.zip.sha256
climate-control-upgrade --target beta --version 0.5.35-dev
```

Alternatively use `climate-control-upgrade --auto` if this is the latest eligible release. Reload the browser after the upgrade. Production remains unchanged. Existing GitHub configuration is retained.

## Acceptance checks

- Open a device from Devices, the topology tree, or a topology tile. All use the shared popup. The dedicated Topology tab opens with the available location tree collapsed. Assigned locations use responsive tiles; expand the vertical rail, add a link by dragging a location or pressing plus, remove links individually. Existing links remain, and duplicate links are prevented. On small screens the available locations pane replaces the assigned view while expanded.
- Physical home/floor/room paths are no longer displayed on device tiles; provider paths remain. Assignment information is in the device Topology tab and tree.
- Homes, floors, rooms and devices use distinct typography, icons and hierarchy guides. Device serial numbers appear below the readable label. Unassigned devices remain last.
- The fixed Locations toolbar offers Home, Floor and Room. Floor and Room are disabled until a valid parent or descendant is selected. New entities are selected after saving. Save, Duplicate, Delete and other labelled topology actions share one style and matching icons; delete retains confirmation. Other tabs and global theme colours are unchanged.
- Test drag-and-drop, multiple assignments, move/cancel, bridge-only floor assignments, duplication, both themes, and viewport scrolling. Beta physical control remains disabled. No data migration is needed. See VALIDATION.md for tested and untested behavior.

## Beta HAP troubleshooting

HAP services and pairing stores are separate for production and beta. Check `systemctl status climate-control-beta-hap.service --no-pager` and `journalctl -u climate-control-beta-hap.service -n 80 --no-pager`. If the service is installed but stopped, start it with `systemctl enable --now climate-control-beta-hap.service`; enable `climate-control-beta-hap-monitor.timer` when monitoring is desired. A bridge advertised as already paired but not owned by beta cannot be connected using the current initial-pairing workflow. Do not reset the bridge or copy pairing credentials from production as a troubleshooting step. A separate read-only sharing mechanism would require additional design and testing.
