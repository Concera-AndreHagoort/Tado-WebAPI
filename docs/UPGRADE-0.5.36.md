# Climate Gateway 0.5.36-dev - normal upgrade

Full data-preserving release based on v0.5.35-dev. Schema remains 016. Do not reset the installation or databases. No launcher update is required.

## Upgrade beta

Copy the full ZIP and checksum into `/home/concera/tado/chatgpt`:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.36-dev.zip.sha256
climate-control-upgrade --target beta --version 0.5.36-dev
```

Alternatively use `climate-control-upgrade --auto` if this is the latest eligible release. Reload the browser after the upgrade. Production remains unchanged. Existing GitHub configuration is retained.

## Acceptance checks

- All existing Dashboard groups are expanded for a new browser/user preference.
- Click a group heading to collapse or expand its tiles. The chevron changes direction and the group name and zone count remain visible.
- Collapse a group, refresh data and reload the page; the group remains collapsed. Other groups remain independent. New groups are expanded.
- Sign out and sign in again as the same user; the preference is restored in the same browser. Another user or environment has its own preference. The setting is not synchronized to other browsers or devices.
- Verify both themes and mobile layout. Summary counts, provider warnings and automatic monitoring are unchanged. Collapsing does not hide a provider home from monitoring or modify the physical topology.
- The current Dashboard still groups by provider homes; this does not introduce a physical topology-based Dashboard. The existing provider homes representing floors can be collapsed independently.
- Existing beta HAP pairing limitations remain unchanged. No production pairing changes are needed.
