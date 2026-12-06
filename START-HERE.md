# Climate Gateway 0.5.34-dev - normal upgrade

Full release based on the verified v0.5.33-dev archive. Schema revision remains 016. Do not run a fresh start or change the databases. Existing GitHub configuration and launcher are unchanged.

## Upgrade beta

Copy the release ZIP and checksum into `/home/concera/tado/chatgpt`:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.34-dev.zip.sha256
climate-control-upgrade --target beta --version 0.5.34-dev
```

`climate-control-upgrade --auto` can also install this release if it is the newest eligible archive. Reload the browser after the upgrade; asset URLs have a new version. Production is unchanged.

## Acceptance checks

- Open a device in Devices, from a topology tree entry, or from a topology card. All use the same popup. Linked topology lists full physical location paths with individual remove actions and a picker to add a link; advanced administrator permissions still apply.
- Assign an unassigned device by dragging it from the tree or overview to a valid location. Drag an already linked device to another location: Assign retains links; Move replaces the source link; Cancel changes nothing. From a card with multiple links, choose the source to move. A drop onto an existing location is a no-op.
- The overview cards have no assignment dropdown or redundant Details button. A selected location retains its Add device option. Devices can also be linked from the popup as an accessible alternative.
- Both panes scroll independently and fit available desktop viewport height; edge scrolling works during drags. On narrow screens they stack. Internet Bridges may be assigned to floors; ordinary devices may not. Device cards keep the v0.5.33 palette.
- No new migration. Verify on beta before promoting to production. For the existing launcher/GitHub setup see `application/docs/UPGRADE-0.5.32.md`.
