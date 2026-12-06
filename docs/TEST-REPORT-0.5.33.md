# Climate Gateway 0.5.33-dev - validation

This is a focused stylesheet correction based on the verified v0.5.32-dev ZIP. The release includes the full application and unchanged deployment scripts and launcher. Schema remains 016.

## Passed in this revision

- Chromium pointer-drag fixture at 1440px in light and dark mode, with computed style parity across Devices and Topology and comparisons against Dashboard, Providers, Audit and API Explorer card surfaces. Verified shared theme tokens, device emblem and status chip backgrounds, and that offline status text remains distinct. The fixture exercises real mouse drag operations backed by the PHP topology model.
- Physical topology browser fixture: 1280px light and 390px dark.
- Main-page browser fixture covering Dashboard, Devices, Providers, Audit and API Explorer: 1280px light/dark and 390px dark.
- PHP syntax checks for the two version-stamped PHP entry points and JavaScript syntax check.
- Full archive integrity and SHA256 verification.

## Limitations

One initial dark-mode drag fixture encountered an asynchronous DOM replacement during a preceding assignment save. The fixture now waits for the save to finish before beginning the next drag; both themes then passed. No runtime drag code was changed. No live server, physical device, real MySQL or GitHub publication test was performed for this styling-only revision. The broader v0.5.32 validation report is retained as historical evidence, not a fresh run of all its tests. The production environment is not modified by the beta upgrade procedure.
