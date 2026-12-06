# Climate Gateway 0.5.38-dev - normal upgrade

Full data-preserving release based on v0.5.37-dev. Schema remains 016. Do not reset the installation or databases. No launcher update is required.

## Upgrade beta

Copy the complete ZIP and checksum into `/home/concera/tado/chatgpt`:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.38-dev.zip.sha256
climate-control-upgrade --auto
```

Alternatively specify `climate-control-upgrade --target beta --version 0.5.38-dev`. Reload the browser after the upgrade. Existing publication configuration is retained. Production remains unchanged.

## Acceptance checks

- Create a home, floor or room. A themed modal opens with the name input focused; whitespace-only names are rejected and Enter submits valid input. Escape and Cancel make no changes.
- Duplicate a floor or room using the same modal. Room copying defaults to enabled for floors; device assignment copying is opt-in. Existing devices are linked, not cloned.
- Delete a location, import provider rooms, or drop an assigned device into Unassigned devices. Verify the themed confirmation and cancel before testing any destructive action.
- Check provider removal, bridge separation and passkey removal dialogs without removing production credentials. The app-owned dialog sits above the existing account popup.
- Check light/dark and narrow viewports. Existing application navigation, device tiles and global theme are unchanged.
- Browser-controlled PWA installation and WebAuthn interfaces are not native JavaScript alert/confirm/prompt dialogs; these platform interfaces remain unchanged.
