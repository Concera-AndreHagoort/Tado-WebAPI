# Climate Gateway 0.5.39-dev - normal upgrade

Full data-preserving release based on v0.5.38-dev. Schema remains 016. Do not reset the installation or databases. No launcher update is required.

## Upgrade beta

Copy the complete ZIP and checksum into `/home/concera/tado/chatgpt`:

```bash
cd /home/concera/tado/chatgpt
sha256sum -c climate-gateway-v0.5.39-dev.zip.sha256
climate-control-upgrade --auto
```

A normal upgrade now verifies or provisions the HAP Python runtime and enables the selected environment's HAP daemon, HAP monitoring timer and cloud monitoring timer. Missing Python dependencies may require access to configured package repositories. The existing PHP/MySQL/Apache infrastructure must be available. The installer checks the HAP JSON socket as www-data. An exact same-release rerun verifies and repairs the monitoring infrastructure without reinstalling application data; healthy services are not restarted. Explicitly paused provider accounts remain paused; systemd monitoring timers are enabled on normal upgrades. A usable existing root-protected runtime can be reused without modification; new runtimes are provisioned separately. No pairing or unpairing operations are performed by the installer.

## Acceptance checks

- Run the upgrade and check `systemctl status climate-control-beta-hap.service --no-pager` and `systemctl list-timers --all 'climate-control-*' --no-pager`.
- Open Providers > Add provider and refresh discovery. A bridge already paired outside beta may be visible but cannot be paired again by PIN. Separate controller enrollment and controller revocation are not implemented in this release. Do not reset or unpair production bridges.
- Verify the spacing above the first provider card, between the action buttons and around separators in light and dark modes. No new navigation or palette.
- Repeat `climate-control-upgrade --auto` and verify healthy beta units are not restarted. Production remains unchanged.
- Keep production and beta databases, configuration, HAP credentials and measurements. Existing GitHub publication configuration is retained.
