# Climate Gateway 0.5.37-dev - normal upgrade

Full data-preserving release based on v0.5.36-dev. Schema remains 016. Do not reset the installation or databases. No launcher update is required.

## Upgrade beta

Copy the complete ZIP and checksum into `/home/concera/tado/chatgpt`:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.37-dev.zip.sha256
climate-control-upgrade --auto
```

Alternatively specify `climate-control-upgrade --target beta --version 0.5.37-dev`. Reload the browser after the upgrade. Existing publication configuration is retained. Production remains unchanged.

## Acceptance checks

- Open Topology in light and dark mode. No vertical hierarchy connector lines appear between homes, floors, rooms and devices.
- Indentation, icons, headings, counts, drag handles, row styling, scrollbars and navigation are unchanged.
- Verify tree expansion, device drag/drop and popup assignment management. Dashboard collapse preferences remain intact.
