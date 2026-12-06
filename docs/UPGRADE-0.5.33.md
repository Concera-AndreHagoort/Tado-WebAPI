# Climate Gateway 0.5.33-dev - normal upgrade

This full release is based on v0.5.32-dev. Only the device card stylesheet, regression fixture, version metadata and release documentation change. Schema remains 016. Do not reset the installation.

## Upgrade beta

Copy the release ZIP and checksum into `/home/concera/tado/chatgpt` and run:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.33-dev.zip.sha256
climate-control-upgrade --target beta --version 0.5.33-dev
```

`climate-control-upgrade --auto` can also install this release if it is the newest eligible archive. The existing launcher and GitHub publishing configuration are unchanged. Production remains unchanged during a beta deployment. Reload the browser after the upgrade; asset URLs include the new version.

## Acceptance checks

- Compare Devices and Topology tiles with the Dashboard, Providers, Audit and API Explorer in both light and dark mode. All card surfaces inherit the global theme `--panel`, text `--ink`, and the same accent, muted and border colors. Device emblems and status chips use the shared `--bg` token.
- Offline and low-battery status indications remain colored, without introducing a separate fixed palette for the entire card.
- All topology drag-and-drop, assignment, duplication, paths and device-type icons from v0.5.32-dev are retained. The topology-specific drag handle and assignment controls remain.
- Existing provider accounts, authorization, history and topology are retained through the normal upgrade process. No new migration is needed.
- For the unchanged launcher installation and GitHub setup instructions, see `application/docs/UPGRADE-0.5.32.md`.
